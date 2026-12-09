# Search subsystem — pattern & contract (`app/Services/Search/`)

Governing reference for global record search: the spotlight, the "attached pipeline" chain view, the lazy per-record history accordion, and the attach/detach link write path, and the read-only link audit. Backs `SearchController` (`/api/search/spotlight`, `/api/search/chain`, `/api/search/history`, `/api/search/audit`, `POST /api/search/link`); see CLAUDE.md's HTTP surface for the route list. Where this file and a domain doc conflict, the domain doc wins. Read-only by design except `SearchLinkService`: links are derived at read time, nothing is written (no observer, no auto-copy of links, no cache).

## 1. Layout

```
app/Services/Search/
├── SearchService.php        facade: wires the parts, owns the public API and the response payload
├── SearchLinkService.php    attach/detach PR/PI/PO to a RegisteredOrder (the only write path)
├── SearchAuditor.php        read-only link audit (indirect / orphan / mismatch), segmented keyset scan
├── Support/
│   ├── SearchRegistry.php   per-model search config (all()), chain meta (meta()), memoized permission check (can()), register URL
│   └── SearchLabels.php     final, all static: normalizeTerm, d, formatMoney, formatDate, enumLabel, fieldLabel, primaryIdentifier, byLine, statusMap, labelMap
├── Spotlight/
│   ├── HitFinder.php        per-model ranked hits, EAV fallback, by-user hits
│   └── ResultGrouper.php    hits -> cards (best/deal/unregistered/other), RO attach/adjacency, lookups, search-match breadcrumb
├── Chain/
│   ├── LinkWalker.php       the six-row link walk (one UNION ALL query per wave), edge memo, reserved anchor key
│   ├── ChainContext.php     reference resolution, link walk, stage fetch/prune
│   └── ChainBuilder.php     stage entries, link tags, mismatch flags, label maps, anchor details
└── History/
    └── HistoryFeed.php      merged status + audit rows, max 10
```

| Class | Role |
|---|---|
| `SearchService` | Facade; constructor builds ONE `SearchRegistry` and ONE `LinkWalker` and injects them into the parts. |
| `SearchLinkService` | `ACTIONS`/`TYPES` consts, `viewableTypes()`, `linkStatuses()`, `link()`. |
| `SearchAuditor` | `final`; consts `CHECKS`, `ROW_CAP` 30, `SEGMENT` 100, `MAX_SEGMENTS` 10, `DETAIL_CAP` = `ROW_CAP` (30); `run($check)`, `withSegment($size)` / `withDetailCap($n)` (test hooks, each returns a clone). Built by the facade from its registry. |
| `SearchRegistry` | Consts `PIPELINE`, `LINK_STAGES`, `THEME`; `all()`, `meta()`, `can()`, `registerUrl()`. |
| `SearchLabels` | Stateless formatting/lookup helpers shared by every part. |
| `HitFinder` | `findHits()`, `userHits()`; limits `HIT_LIMIT` 6, `SECONDARY_LIMIT` 3, `EAV_LIMIT` 20, `EAV_THRESHOLD` 3; ranking and EAV hits. |
| `ResultGrouper` | `groupHits()`, `withLookups()`, `truncatedGroups()`, `buildBreadcrumb()`; `GROUPS`. |
| `LinkWalker` | `walkLinks()`, `reserve()`; `WALK_ROUNDS` 3, `STAGE_CAP` 50; `LINKS` is a public const (the auditor reads it). |
| `ChainContext` | `build()`: reference resolution, link walk, stage fetch/prune (`keepLinked()`, `resolveRoIds()`). |
| `ChainBuilder` | `pipeline()`, `details()`; stage entries, link tags, mismatch flags, label maps (`resolveMaps()`). |
| `HistoryFeed` | `rows()`. |

Tests mirror this as ONE master file, `tests/Feature/Services/Search/SearchSubsystemTest.php` (no test subfolders, same as `Calendar/` and `Imports/`).

## 2. Wiring rule and public API

`SearchService` is a per-request instance built with `new`/`app()` — never a container singleton. It creates exactly one registry and one walker and shares them with every part (the auditor gets the registry).

```php
public function emptyResponse(): array
public function search(string $term, ?string $only = null): array     // spotlight
public function chain(string $type, int $id): array                    // attached-pipeline chain for one anchor record
public function history(string $type, int $id): array                  // {rows:[{at,who,text}]}, max 10, empty on any gate failure
public function audit(string $check): ?array                           // {check,rows,limit,truncated,capped,window_ended,unavailable,checked}; null when the gate fails
```

`search()` response keys: `results[]`, `truncated`, `groups_truncated`, `breadcrumb`, `by_user`. `chain()` keys: `anchor:{type,id,details}`, `register_url`, `reference`, `chain[]`, `breadcrumb`, `can_link`, `link_types`, `link_statuses`, `link_status_labels` (or `['anchor'=>null,'chain'=>[]]`). `audit()` keys: `check`, `rows[]`, `limit`, `truncated`, `capped`, `window_ended`, `unavailable`, `checked[]` (section 9). These keys are consumed by `resources/js/alpine/components/search.js` and `resources/views/livewire/landing-page/search.blade.php` — renaming one breaks both.

**`SearchRegistry::all()`** (memoized per registry instance — carries closures, deliberately never put in the cache store) is the single source of per-model search config: 8 operational + 6 master-data model entries, each with `model`, `icon`, `color` (mapped to a Tailwind `THEME` class string), `by_user` (whether an unmatched search term additionally tries `user_id = $byUser->id`), `url` (edit-route closure), `label`, `search` (columns), `with` (eager loads), `progress` (columns used for the completion-% ring), `title` (display-title closure). `details` (label/closure pairs) are NOT sent per spotlight result (that cost up to ~30 queries); `chain()` computes them lazily for the OPENED record only as `anchor.details:[{label,value}]` (`ChainBuilder::details()`, `loadMissing($cfg['with'])`, null-safe, empty values skipped), for every registry type including master data. `SearchRegistry::PIPELINE` (the 8 operational stages) is the single source of truth for pipeline order; `meta()` returns the per-model chain config (`identifier`/`status_columns`/`extra` fields + a `ros` resolution strategy + a `fetch` closure) in `PIPELINE` order.

## 3. Controller input contract

(`SearchController`, and `WorkspaceController` for `/workspace/records`.) Only a STRING `q` / `type` and an `id` are honoured; any other shape (arrays, objects, missing) is treated as empty and answers the empty response, never a 500. For `/api/search/chain` and `/api/search/history` the `id` must match `^[1-9]\d{0,17}$` (so `1.5`, `1e3`, negatives and huge values are rejected); `q` is capped at 100 characters (`mb_substr`, `mb_strlen` for the 2-char minimum). The HTTP layer is pinned by `tests/Feature/Http/{Search,Workspace}ControllerTest.php`.

## 4. Authorization

Each public method gates per pipeline model via `SearchRegistry::can($model)` (a memoized `userCan()`, `app/Utils/helpersPattern.md`) — otherwise any authenticated user could pull any model's full record regardless of their Spatie permissions. `search()` silently skips a registry entry the user can't view (a spotlight hit for a model you can't see just doesn't appear — no error). `chain($type, $id)` returns the empty `['anchor' => null, 'chain' => []]` response if the user can't view the anchor's own type; for the other 7 pipeline stages a stage the user cannot view reports `attached:false`, `count:0`, `truncated:false`, no `register_url` and breadcrumb `missing` — never a count, an id or a label. The four link stages (PR/PI/PO/RO, `SearchRegistry::LINK_STAGES`) are still read internally so bridges keep working; a user without RO view gets the opened record as the reference (never the hidden RO's id or baseline) and `search()` treats registration as unknown for them (no `unregistered`/`no_ro`/deal folding). `history()` additionally requires the model view permission, and the audit source requires `activity.view`.

Gate locations (each pinned by `HttpEndpointAuthorizationTest`, except the audit gate, which shares its needle with `chain()` and is covered by `test_audit_is_gated_and_unknown_checks_are_empty` + the controller 403 test):

| Gate | Where |
|---|---|
| `userCan` per model | `SearchRegistry::can()` |
| `userCan(RegisteredOrder::class, 'edit')` for `can_link` | `SearchService::chain()` |
| `userCan(RegisteredOrder::class, 'edit')` + `can(RegisteredOrder)` for the audit (else `null`) | `SearchService::audit()` |
| `registered_order` view + edit + the type's view | `SearchLinkService::canLink()` |
| `can('activity.view')` for audit rows | `HistoryFeed` and `ChainContext` |

## 5. Spotlight: `search($term, ?$only = null)`

Returns every match per model, not one record. An optional `$only` registry key from `SearchLinkService::TYPES` — the controller's `type` query param, invalid values ignored — restricts the loop to that model, skips the EAV and `by_user` fallbacks, and for a type with a `RegisteredOrder::LINKABLE_STATUSES` rule applies the same `whereHas('status')` filter so the hit limit is spent on eligible records only. `SearchLabels::normalizeTerm()` = `LocalizedMatcher::foldDigits()` + lower-case + strip the `SearchLabels::SEPARATORS` const (`-`, whitespace, `_`, `/` — the frontend highlighter mirrors exactly this set, so keep them in step).

Per model ONE pass (`HitFinder`): a separator-stripped `REPLACE(...) LIKE %term%` (`addcslashes`-escaped against `% _ \`), `HIT_LIMIT` 6 per operational model (3 for master data), ordered in SQL by exact → prefix → contains then `id desc`. Results are flat `results[]` with `group`: `best` (own-identifier exact match; `contract_no` never counts as "own"), `deal` (ONE card per RO deal, the RO's own result with `matched[]` chips of the other records that hit — a record shared by two live ROs chips into both), `unregistered` (`no_ro:true`, plus `register_url` when the user holds `registered_order.create` AND `.view`), `other` (master data). Deal resolution is one batched adjacency read (`ResultGrouper::attachOrders()`), not per hit.

EAV `entity_attributes` is a FALLBACK only: all hits `< EAV_THRESHOLD` (3) and `mb_strlen(term) >= 3`, one query over scalar JSON values/keys (`JSON_TYPE` guard so nested property names never match, lower-cased for the binary JSON collation) then `whereKey` loads. The `by_user` lookup (`SearchService::userMatch()`) runs only when there are zero hits AND the user holds `user.view` (otherwise a name search would disclose user ids/names). SQL ranking and `isExact()` use the same own-number columns (`contract_no` never ranks as an own number); the stripped-column expression also removes TAB/LF/CR like PHP's `\s`; Shipment is searchable by `contract_no` and `notes`.

`groups_truncated:[group keys]` lists every group where a model hit its limit, so the UI shows the refine notice for any group, not only deals. A hit whose only RO is soft-deleted (or a registration the user cannot see) is classified from the LIVE resolved RO ids, never the raw FK. Each result carries `status` (localized) + `status_en` (stored English name, the frontend colour key), `contract`, `by:{creator,editor|null,at}` (one batched user query), `exact`, `matched`; `truncated` flags a model that hit `HIT_LIMIT`. Spotlight `matched` chips carry `mismatch` (the kinds, `contract|currency|seller|buyer|incoterms`, where the chip's record differs from the deal's RO, from `SearchLabels::mismatches()` on already-loaded columns, zero queries; the UI tints the chip red with a tooltip) and `status_en` like the cards, so the picker can apply `link_statuses` to both (an unknown status is treated as ineligible). The `breadcrumb` is the *search-match* breadcrumb (`ResultGrouper::buildBreadcrumb()`: `missing` before the last-found stage, `upcoming` after, `completed` for found), distinct from the chain's *attachment* breadcrumb. Query budget (pinned by tests, all permissions + EAV fallback): <= 39, measured well under.

## 6. Chain: `chain($type, $id)`

Resolves the anchor record, then walks `SearchRegistry::PIPELINE` using `SearchRegistry::meta()`. Registered Order (RO) id resolution (`ChainContext::resolveRoIds()`) branches per anchor type: `self` (anchor IS the RO), `payment` (anchor is a `Payment`, resolves via its polymorphic `targetable` — RO directly, or PO → RO via `PurchaseOrder::registeredOrders()`), or a named `relation` (belongsTo/pivot, loaded via `loadMissing`). As it walks the pipeline it accumulates `poIds`/`shipmentIds` from the PO/Shipment stages' own resolved records, since `Custom` needs both RO ids and shipment ids, and `Payment` needs both RO and PO ids. All FK/lookup labels (`Status`, `Company`, `Bank`, `Currency`) are resolved in **one batched `whereIn` pass per type** across the entire chain (`refs` accumulator collected during the per-record build, resolved once via `ChainBuilder::resolveMaps()` after the full stage loop) — N+1-free by construction. Returns `anchor`, `reference`, `chain[]` (8 entries, each `attached`, `count`, `truncated` + `records[]`) and `breadcrumb` (`completed`/`missing` per stage, derived purely from `attached`).

**Chain derivation (links are walked across all six link tables, not only through an RO):** the **reference** is the RO if the anchor has one (directly or reached through other records), else the anchor itself; `reference` = `{type,id,identifier,contract,currency,seller,others[]}` (`others` = re-anchor chips for the anchor's other ROs, clicking one re-runs `chain('registeredOrder', id)`; entries also carry the RO's registry `url`, only returned with `registered_order.view`). `LinkWalker::walkLinks()` is ONE generic frontier walk over the six-row `LINKS` const (the three RO pivots + PI-PR, PI-PO, PO-PR), max `WALK_ROUNDS` 3 rounds, ONE `UNION ALL` query per wave (portable MySQL 5.7/8, no CTE/window), soft-deleted neighbours excluded in the same query, adjacency memoized per walker instance (`expanded`). When the reference is an RO the walk never crosses to another RO, and nodes (depth >= 2) attached to a DIFFERENT live RO are dropped. Every record is tagged relative to the reference: `direct` (real pivot/FK link to it), `indirect` (reached only through another record; `via` = that record's identifier, or the stage label when the user cannot view the bridge's stage), `null` for the reference. BankProfile/Shipment/Custom keep their hard `registered_order_id` FK, Payment its `targetable` morph (a Custom reachable only through its shipment, or a PO payment, is `indirect`). Caps: `STAGE_CAP` 50 per stage (newest first, the opened anchor always keeps a slot), surfaced as `truncated`.

`mismatch` = `{contract|currency|seller|buyer|incoterms: the record's OWN value}` computed in PHP (`SearchLabels::mismatches()`, shared with the audit) from already-loaded columns against the reference baseline (contract compare ignores `SEPARATORS`; only when both sides are filled; PI/PO/RO seller+currency+buyer, PO/RO incoterms, PI/RO/Shipment/Custom `contract_no`, BankProfile `requested_currency_id`, no Payment currency) — zero extra queries; missing company/currency/user rows fall back to `#id`. Each record also carries `by`, `opened`, `history` (same rule as `InfoComponents`: statusHistories OR audit permission + `activities()`). A stage the user cannot view is suppressed entirely (section 4).

`chain()` also returns `anchor:{type,id,details}` and a TOP-LEVEL `register_url` for the opened record (prefilled `purchase_request_id`/`proforma_invoice_id`/`purchase_order_id` for PR/PI/PO anchors, blank create URL otherwise, `null` for master-data records and without BOTH `registered_order.view` and `.create`); it is `null` once the chain's reference is an RO (the record already has an order, or is one) — only records WITHOUT an order get the "Register order" action; there is no stage-level `register_url`. A payment whose live target is a PO with no RO uses that PO as the reference (the payment is tagged `direct`, its target being the reference). The foreign-RO check runs per wave BEFORE the 50-cap accounting (a fully foreign wave can never crowd out valid nodes). Enum-like `extras` (`urgency_level`, `incoterms`, `clearance_type`) are localized through `'enum:<lang key>'` extras in `SearchRegistry::meta()` (`SearchLabels::enumLabel()`); unknown values pass through. Date `extra` fields (`type: 'date'`) go through `SearchLabels::d()`, which delegates to `adaptiveDate()` (optionally with time), so they follow the `calendar_type` contract (`helpersPattern.md`). Statuses resolve with trashed rows included (`SearchLabels::statusMap()`), so a record pointing at a deleted status still shows its label (each chain status also carries `live`, false when trashed, which the card Attach button needs because the server's eligibility check only counts live statuses); `details` money values go through `SearchLabels::formatMoney()` with the already-loaded currency. Candidates are admitted newest-first per wave (edges ordered by to-stage, child id DESC). Budget: <= 31 queries even for a branched three-hop PR with every permission (measured 26; spotlight measured 21 of 39; pinned by tests).

`chain()` also returns a top-level boolean `can_link` (true only when the reference is an RO, the user holds `registered_order.edit` AND can view at least one of PR/PI/PO) plus `link_types` (the viewable subset of `purchaseRequest|proformaInvoice|purchaseOrder`, empty when `can_link` is false; `SearchLinkService::viewableTypes()`), and `link_statuses` (type key to the allowed English status names from `RegisteredOrder::LINKABLE_STATUSES`, `[]` = no rule; `[]` overall when `can_link` is false) plus `link_status_labels` (English status name to localized name for those allowed statuses, one query via `SearchLinkService::statusLabels()`; `[]` when `can_link` is false) so a card can say which status an indirect record still needs; the frontend offers Attach (picker, on the RO reference) and, per record card, Detach on `direct` PR/PI/PO records and Attach on `indirect` ones; both card buttons use an inline two-click confirm and the same `POST /api/search/link`, so no backend rule differs between the picker and the card button.

**Known limits** (only when one stage holds >50 records): an older wave can fill the stage before a newer record reached in a later wave is considered, and the opened record's `via` can be lost if its only bridge falls outside the cap.

## 7. History: `history($type, $id)`

A MERGED feed (`HistoryFeed::rows()`) — status history (when the model has `statusHistories`) plus audit rows (`AuditChanges::LOG_NAME`, only when the user has `activity.view` and the model has `activities()`), each source ordered `created_at DESC, id DESC` BEFORE its limit, merged newest first, 10 rows total, `at` includes the time of day, narrow columns, causer/user eager-loaded, uniform `{at,who,text}`; `{rows:[]}` on any gate failure (one source never hides the other's rows). The frontend fetches it only on the first expand of a card's History accordion — nothing history-related is in the search/chain payloads.

## 8. `SearchLinkService`

`link($action, $roId, $type, $id): array{status, body}` backs `POST /api/search/link` (`search.link`, body `{action: attach|detach, ro_id, type: purchaseRequest|proformaInvoice|purchaseOrder, id}`): 200 `{ok, changed}` (idempotent), 403 without `registered_order.edit` or the linked type's `.view` (no new permission), 404 when the RO/record is missing or soft-deleted, 422 on invalid input; messages are `dashboard/strings.search_link_*`.

Attach reuses the form's eligibility (`RegisteredOrder::LINKABLE_STATUSES`, shared with the form's `modifyQueryUsing`: PR Authorized/Conditional, PO Approved, PI none); an already-linked pair is checked first under the lock and stays an idempotent `changed:false` even if the record left its eligible status; only a NEW attach of an ineligible record answers 422 `search_link_error_ineligible`, detach of an existing link is always allowed. Everything runs in ONE transaction that `lockForUpdate`s and re-reads the RO and the record (404 if gone), so a lost race ends as idempotent `changed:false`, and `$order->save()` is inside it so a failing observer rolls the whole change back. By design it does NOT rebuild RO items/totals (the form does that only in its own editable state). It mirrors the RO edit form: `syncWithoutDetaching`/`detach` on the RO's own belongsToMany relation (pivots have no `deleted_at`, unique pair index) plus one `AuditChanges::LOG_NAME` `updated` entry (`purchase_requests|proforma_invoices|purchase_orders` old/new identifier, the form itself logs no pivot changes), then `$order->save()` so the `saved` observers fire (calendar pivot routing, `ReportCheckObserver` cache invalidation). A no-op attach/detach writes and fires nothing.

## 9. `SearchAuditor`

`SearchService::audit($check)` backs `GET /api/search/audit?check=` (`search.audit`, `auth` middleware) and returns `{check, rows, limit, truncated, capped, window_ended, unavailable, checked}` (`limit` = `ROW_CAP`, echoed so the UI never hardcodes it; `checked` = the localized type labels the check covered; `unavailable` = the user may view none of them, the scan is then skipped and `rows` is empty). It is a landing-page data-hygiene panel for people who maintain RO links; it reads the six link tables and writes nothing (no cache, no tables, no new permission).

**Gate:** `userCan(RegisteredOrder::class, 'edit')` AND `SearchRegistry::can(RegisteredOrder::class)`; otherwise `audit()` returns `null` and the controller answers 403 (`search_audit_forbidden`). A `check` outside `SearchAuditor::CHECKS` (missing, non-string, unknown) is 422 (`search_audit_error`) before the service is touched; calling the service directly with an unknown check returns an empty result. Availability follows `SearchRegistry::can()`: `orphan` needs at least one viewable PR/PI/PO type and scans only those; `indirect` also needs RO view; `mismatch` needs RO view and at least one viewable type that has a compare map (PI/PO). Child records of types the user cannot view are left out.

Each check mirrors the chain's rules, so a row means "the chain would show this problem":

| Check | Rows (the row is...) | `records[]` children |
|---|---|---|
| `indirect` | a live RO with a PR/PI/PO attached only through another record (PI-PR, PI-PO, PO-PR pivots) that has NO direct link to any live RO (the chain's foreign-RO rule: a record bridged by a neighbour that belongs to a different live RO is not reported); soft-deleted records/ROs ignored | the indirect records (`kinds` empty), newest id first per type |
| `orphan` | a PR/PI/PO with no live RO within three links: `LinkWalker::WALK_ROUNDS - 1` (2) pair-hops over live records through the three non-RO pivots, plus its own direct RO link, exactly the chain's reach. Never read it as "no order at all" | none |
| `mismatch` | a live RO whose directly linked PI/PO differ from it in a compared field (PR has no compare map, so it never flags) | the differing records with `kinds` = localized `search_audit_kind_{contract|currency|seller|buyer|incoterms}`; the flag wording is deliberately plain-language for non-technical users (`search_audit_difference`, `search_mismatch_inline`, `search_mismatch_tip`: what differs, both values, which one is probably wrong) |

`SearchLabels::mismatches()` is the ONE comparison, shared with the chain's per-record `mismatch` flags: same fields, same `SEPARATORS`-insensitive contract compare, both sides must be filled; the baseline is the RO's own compare columns. `LinkWalker::LINKS` is a public const so the auditor derives its pivots, columns and direct-RO map from the same six-row source as the chain.

**Row shape:** a shared entry `type`, `id`, `icon`, `color`, `identifier`, `name` (`formatted_name_without_date`), `contract` (only PI and RO have `contract_no`, else null). A master row (RO for indirect/mismatch, the PR/PI/PO itself for orphan) adds `label`, `theme`, `url` (registry edit route, NOT edit-gated: same parity as spotlight/chain cards), `created` (`SearchLabels::d()`, follows the `calendar_type` contract; `created_at` is in the shared `columns()` select), `status` (localized) + `status_en` (via `SearchLabels::statusMap()`), `records[]` capped at `DETAIL_CAP` (30, same as `ROW_CAP`) and `more` (the remainder count). An orphan master row also carries `register_url` (`SearchRegistry::registerUrl($type, $id)`, null without `registered_order.view` + `.create`). A `records[]` child is only the shared entry plus `kinds[]` (no `url`/`label`/`theme`; mismatch kind labels, empty for indirect) and `diffs[]` (mismatch only, the `search_audit_difference` line `Field: this record says X, but the order says Y`, e.g. `contract: this record says CT-200, but the order says CT-100`; currency/seller/buyer (one shared `Company` lookup) and incoterms (localized label) are shown as names through one batched lookup per entity type per segment, `#id` only when the record is gone). Eager loads (`NAME_WITH`) and selected columns (`NAME_COLUMNS`) exist only to feed `formatted_name_without_date`.

**Segmented scan** (`walk()`): the sources (the RO model for `indirect`/`mismatch`; every viewable type for `orphan`) are read in keyset segments, `id DESC`: `SEGMENT` 100 ids per fetch, fetched as 101 so the look-ahead tells an exactly-full segment from "more records" (a source closes when the look-ahead finds nothing further). `MAX_SEGMENTS` 10 is a GLOBAL budget of segment fetches per run, spent round-robin across sources (not per source). Each segment is analysed with batched queries (no per-record queries) and its rows are appended; the scan stops early once rows exceed `ROW_CAP` (cap + 1 reached). Final rows are cut to `ROW_CAP` 30 newest first: `orphan` sorted `created_at DESC, id DESC` (so one type's flood cannot starve the others), the RO checks `id DESC`.

Flags: `capped` = more than `ROW_CAP` problems were found (list cut); `window_ended` = the fetch budget ran out while a source still had older records (they were not checked); `truncated` = `capped || window_ended`. The UI words the two differently.

Per-segment query bounds (pinned, `withSegment()` lowered): `orphan` up to 7 queries per PR segment / 5 per PI / 5 per PO, `mismatch` up to 13 (11 + one batched `Company` and one `Currency` name lookup via `SearchLabels::labelMap()` for the `diffs` names; a deleted record falls back to `#id`, same as the chain), `indirect` up to 17; the test asserts `MAX_SEGMENTS * bound + 5`.

**Known accepted limits:** `orphan` is a bounded sample of the most recent records per type, so newer orphans behind a full segment of linked records can be skipped within the budget; a single RO with thousands of linked records (fan-out) is read in full before the `DETAIL_CAP` slice; a flagged record beyond the chain's 50-per-stage cap is not shown when its RO is opened; `url` is not edit-gated, so Open & Edit on a view-only orphan's chain answers 403.

Frontend: `search.js` audit state and the Audit panel in `search.blade.php` (master rows carry the registry `url`; children do not, so the UI opens an RO's records through the RO row, see `scriptPattern.md`; orphan strips render `register_url` with the existing `search_register` label); the panel is rendered only when the Livewire `Search` component's `canAudit` is true, and it lives on its own display-only landing tab «Audit» (header tab gated by the same `userCan` pair; a record click fills the search box and switches to the Search tab — `viewsPattern.md`).

## 10. Hazards

1. **Per-request instance only.** The registry's permission memo (`can()`), the registry memo (`all()`), the walker's `expanded` edge cache and `reserved` anchor key are per instance and never invalidated. Build the facade with `new`/`app()`; registering it as a singleton or reusing it across requests (Octane, a queue worker) serves stale links and stale permissions. The registry carries closures — never cache or serialize it.
2. **One registry, one walker.** The facade creates exactly one of each and shares them. A second `LinkWalker` silently splits the edge memo and breaks the pinned query budgets (spotlight <= 39, chain <= 31).
3. **By-reference arrays stay by-reference:** `$cut`, `$truncated`, `$ctx`, `$refs`, `$seen`, `$edges`. Converting one to a return value drops accumulated state without an error.
4. **`$refs` is resolved once**, after the stage loop (`ChainBuilder::resolveMaps()`); resolving inside the loop reintroduces N+1.
5. **`ChainContext::build()` calls `reserve()` as its first line** so the opened anchor keeps its slot under `STAGE_CAP`; moving it after the walk breaks the cap accounting.
6. **Registry key order matters** (spotlight iterates `all()` in order): `purchaseRequest`, `proformaInvoice`, `registeredOrder`, `bankProfile`, `purchaseOrder`, `payment`, `shipment`, `custom`, `company`, `bank`, `currency`, `product`, `category`, `status`. `meta()` order follows `PIPELINE` instead.
7. **Permission gates are pinned** (section 4 table); moving one must move its `HttpEndpointAuthorizationTest` pin.
8. **Mirrored constants:** `SearchLabels::SEPARATORS` is mirrored by the frontend highlighter in `search.js`; response keys are consumed by `search.js` and `livewire/landing-page/search.blade.php`.
9. **Keep one registry — the auditor is built from the facade's registry.** `new SearchAuditor(new SearchRegistry)` is only for tests; a second registry splits the `can()`/`all()`/`meta()` memos. Like the facade, never make the auditor a container singleton (it memoizes `meta` and the direct-RO map per instance).
10. **Segment size and the per-card record cap are test-lowerable only through `withSegment()` / `withDetailCap()`** (each returns a clone; never mutate the consts). The caps, the look-ahead, the global fetch budget and the `capped`/`window_ended` split are pinned by tests.
11. **One comparison:** change mismatch semantics only in `SearchLabels::mismatches()`; the chain flags and the audit must not drift apart. Likewise the orphan reach must stay `WALK_ROUNDS - 1` pair-hops and the indirect rule the chain's foreign-RO rule.
12. **The orphan nested-EXISTS reach SQL binds the innermost table at each level** (`reachesOrder()` recursion); keep the table aliases/column references intact or a level silently correlates to the wrong table.
13. **Test fixtures:** factories overwrite columns on create (`registered_orders.contract_no` is NOT NULL and auto-generated, invoice numbers are auto-generated), so audit tests set those columns after create.
14. **Indirect children are depth-2 only:** the chain walks three rounds, so a record reached RO → A → B → C shows as indirect in the chain but is not listed as a child of the audit row (the RO is still reported through B; only `records[]`/`count` are incomplete).

## 11. Tests

- `tests/Feature/Services/Search/SearchSubsystemTest.php` — the ONE master file (namespace `Tests\Feature\Services\Search`, 92 tests): spotlight, chain, history, link service, the audit group (indirect foreign-RO rule, orphan chain reach, mismatch kinds, contract on rows, unavailable, look-ahead, `ROW_CAP` + `capped` vs `window_ended`, newest-first, `checked`, segmented scan with its query bounds, the gate and unknown check), including the query-budget test and the `groups_truncated` test.
- `tests/Feature/Http/SearchControllerTest.php` (67 tests) — the HTTP contract (input shapes, status codes, payload keys), incl. audit guest 401, bad `check` 422, no RO edit 403, result shape.
- `resources/js/alpine/components/__tests__/search.test.js` (86 tests) — the factory, incl. the `search audit` group (lazy load, check switching, stale-response guard, error, flags, link-driven stale/reload, row click, `data-card` arrow navigation).
- `tests/Feature/Integrity/HttpEndpointAuthorizationTest.php` — the gate pins from section 4.
