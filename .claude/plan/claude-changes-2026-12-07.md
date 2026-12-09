# Claude work log — 2026-12-07 (last ~12 hours)

Nothing here is committed. All edits are in the working tree. Scope: what the Claude session changed, what was verified, what is still open, and (last section) files that changed in the same window but were NOT Claude's work.

**Update 2026-12-08:** the Search work continued — see section 12 (Search folder refactor, inline Link/Unlink confirm, the Search Auditor, UI/UX rounds). Where sections 4, 6, 7, 8 and 10 name old Search paths or counts, section 12 is authoritative. Section 13 moves the Audit into its own landing tab and supersedes the "Search | Audit" switch described in section 12.

---

## 1. Shared "item summary" column (all line-item tables)

**What users see:** a column listing a record's product lines grouped by product + unit, `name ↔ qty`, first 3 groups with an expandable list, full `name · qty · amount` lines in one `title` on the cell. It is the **second visible column** on every table below. Search is **individual to that column only** (not global), matches product name, English name and code, whole phrase (no word splitting), LIKE wildcards escaped.

| Table | Lines come from | Added queries per list page |
|---|---|---|
| Purchase Request, Proforma Invoice, Purchase Order, Registered Order | own `items` (+ `items.product`, already eager) | 0 |
| Shipment | own `items.product` (in `getEloquentQuery()` only) | +2 |
| Custom | its shipment's items | +2 |
| Bank Profile | its RO's items, narrowed to the profile's own Product/Category target (stored type + id, so a soft-deleted target keeps the restriction; known type with empty id → no lines; no target → all RO lines) | +2 |
| Payment | its target's items: RO / PO / the bank profile's filtered RO items | up to +2 per target type present |

**Files**
- `app/Models/Traits/General/GroupsItems.php` (new) — `groupedItemRows()`, `groupedItemLines()`, overridable `summaryItems()`, per-locale memo, `groupKey()` (name+unit; unrecoverable names group by product/item id so they never merge), `itemName()` (a line's own `name`/`english_name` wins over its product, both trimmed), `sourceLineAmount()`; per-model `itemLineAmount()` contract.
- Models using it: `PurchaseRequest`, `ProformaInvoice`, `PurchaseOrder`, `RegisteredOrder`, `Shipment`, `Custom`, `BankProfile` (+ `TARGET_LINE_PATHS`), `Payment`.
- `app/Filament/Resources/General/TableComponents.php` — `showItemSummary()`, `matchItems()`, `searchConstraint()`, `matchBankProfileItems()`, `targetedBankProfileLines()`.
- `app/Filament/Resources/Operational/PaymentResource/Traits/Table.php` — Payment's own `showItemSummary()` (morph search).
- The 8 root resources (`PurchaseRequestResource`, `ProformaInvoiceResource`, `PurchaseOrderResource`, `RegisteredOrderResource`, `ShipmentResource`, `CustomResource`, `BankProfileResource`, `PaymentResource`) — column placement + the table-query eager loads.
- `lang/{en,fa,fr}/resources/general/strings.php` — `relevant_module.table.items` / `no_items`; PR's own copies removed from `lang/*/resources/purchaseRequest/strings.php`.
- PR number column restored, hidden by default (`PurchaseRequestResource/Traits/Table.php`); PR model grouping memoized earlier in the day.

**Hidden by default (new):** Proforma Invoice seller, Purchase Order PO number, Payment payment number, Shipment ETA status, Shipment document progress.

## 2. Three new shared multi-select filters

In `app/Filament/Resources/General/FilterComponents.php` (+ each table's `Traits/Filters.php`, registered in the root resources):
- **Product** (`itemProductFilter`) — multi-select, searchable, **no preload** (zero queries at page load; Filament only calls the lookup once text is typed, so the hint is the select placeholder). Same relation path as each table's item summary (bank profile: same target restriction; payment: morph). All 8 tables.
- **Contract** (`roContractFilter`) — multi-select over RO contract numbers; mirrors each table's contract column source; RO table includes trashed ROs in its options.
- **No registered order** (`withoutRegisteredOrderFilter`) — toggle on every table except RO; payment = no resolvable RO (RO target missing, PO target without ROs, bank-profile target without RO, or unknown target type).
- Blank selections (`''`, `null`, `[]`) are stripped (`FilterComponents::selected()`) and do nothing. All filters are single `EXISTS` subqueries.
- Lang: `filters.{product,contract,without_ro,product_prompt,contract_prompt}` in the three `resources/general/strings.php`.

## 3. Empty-cell placeholders

- `app/Configurators/FilamentTableDefaults.php` — `TextColumn::configureUsing(...->placeholder(__('resources/general/strings.empty_value')))`: every text column in every table shows «ثبت نشده» / "Not set" / "Non renseigné" instead of an empty cell; a column's own placeholder overrides it (e.g. the contract column's «قرارداد مرتبطی نیست»).
- Column-specific wording (`empty.*` in `resources/general/strings.php`, 6 keys): not scheduled, not issued yet, not assigned, not entered, not linked, no target — applied to dates, reference numbers, parties, amounts, related-record lists and the bank-profile target on PR, PI, RO, PO, Bank Profile, Payment, Shipment, Custom, Correspondence (`Traits/Table.php` of each + `TableComponents`). Ids, stamps, notes, counters, badges and master tables stay generic.

## 4. Search (landing page) — phase 1 + 2 and today's UI tweaks

- Phase 1/2 (earlier in the window): grouped spotlight, 8-stage chain, Attach/Detach of PR/PI/PO to a Registered Order — `app/Services/SearchService.php`, `app/Services/SearchLinkService.php` (new), `app/Http/Controllers/SearchController.php`, `routes/web.php` (`POST /api/search/link`), `app/Models/RegisteredOrder.php` (`LINKABLE_STATUSES`), `app/Livewire/LandingPage/Search.php`, `resources/js/alpine/components/search.js` (+47 vitest tests), `resources/views/livewire/landing-page/search.blade.php`, `lang/*/dashboard/strings.php`. Gate: `registered_order.edit` (no new permission).
- Today's UI: each record card ends with a **Direct link / Indirect link pill** (`search_tag_direct` / `search_tag_indirect`) followed by the **Detach** button (icon + word), vertically centered at the card's far end; Detach exists only for direct links (an indirect record, e.g. PR 16 on RO-261011, has no link row to the RO). The three top pills on each stage row (direct count, indirect count, record count) were removed; the "more than 50" note stays for truncated stages. Unused keys `search_direct_link`, `search_indirect_link` and helper `tagCount()` removed. English toast fixed: «Record linked.» / «Link removed.».
- A record-count pill I added by misunderstanding was reverted.

## 5. Bugs found and fixed in this work

- Search threw "closure … [$term] was unresolvable" → Filament injects closure params by name; renamed to `$search` (shared column + Payment column).
- "Method SelectFilter::searchPrompt does not exist" → removed `searchPrompt()/searchDebounce()` (form-Select-only); hint now `->placeholder()`.
- Shared test too strict (join inside `exists` is fine) → asserts the outer query only.
- Bank profile: category target with empty id showed every uncategorized RO line → now empty; cell and search share one target filter.
- Shipment line with its own name + product showed the catalog name → own name wins.
- Shipment's item eager load moved from the shared `eagerRelations()` to `getEloquentQuery()` so Shipment relation managers on RO/Custom don't pay for it.

## 6. Tests (existing master files only, no new test files)

`tests/Feature/Filament/TableComponentsTest.php` (placement/hidden defaults for all 8 resources, search closures execute, LIKE escaping, filters run against the DB with real/empty/blank values, placeholders, `empty.*` keys), `tests/Feature/Models/{PurchaseOrder,Shipment,Custom,BankProfile,Payment,PurchaseRequest}ModelTest.php` (grouping, zero-query-via-real-resource-query, own-name rule, target restriction, deleted/empty target), `tests/Feature/Filament/*ResourceTest.php` adjustments, `tests/Feature/Services/Search*Test.php`, `tests/Feature/Http/SearchControllerTest.php`, `resources/js/alpine/components/__tests__/search.test.js`.

## 7. Docs updated

`app/Filament/filamentPattern.md` (item summary + query counts, shared filters, placeholder rule), `app/Models/modelsPattern.md` (GroupsItems + bank profile target filter), `app/Services/servicesPattern.md`, `resources/js/scriptPattern.md`, `resources/views/viewsPattern.md`, `gotchasPattern.md` (Filament closure params resolve by name), `CLAUDE.md` (pointer line).

## 8. Verification

- Final clean runs: **tests/Feature/Filament 1,567 passed, 0 failed**; 12 model/Search/lang classes green (incl. SearchService 75, SearchController 63, SearchLinkService 7, LangKeyIntegrity 2); vitest 172 passed; `npm run build` OK; DB row counts (users, roles, permissions, activity_log, bank_profiles, payments, customs, shipments) unchanged before/after.
- Read-only audits: every searchable column's search and every table filter executed against the dev DB (0 failures); render audit of all 24 resources in fa + en, relation managers, Dashboard, Search endpoints (only failure: User list in English, see below); cold reviews for the "wrong method / unresolvable closure" class (none found); whole-tree review of all uncommitted files (no syntax or lang-parity breakage).

## 9. Suggestions declined / cancelled

SearchService full rewrite and grouping-loop rewrite (no measurable gain, high risk); moving PR item attachments/statuses eager loads (shared with detail views); projecting item data into list queries (two batched reads is the floor); status filters → multi-select (cancelled by owner).

## 10. Open issues

1. Not seen in a browser: new per-card pills/Detach layout (RTL, dark mode, narrow widths), item summary expand/title.
2. Bank Profile and Custom list pages run ~150–170 queries per 25 rows (a `companies … json_contains` lookup repeats 51×) — suspected pre-existing, not traced.
3. User list fails under locale `en` (phone country select null label; related to the uncommitted `UserResource.php` timeout change).
4. NotificationSetting filters throw "undefined array key values" on an empty state the real UI may not send.
5. Pint fails on 29 files not part of this work (lang quote/line-ending after the terminology pass, `CalendarActivityAction.php`, a few older files).
6. Contract: bank-profile-targeted payments are not followed by Search; `contracts-report-plan.md` (parked Contracts tab) still in the repo root.
7. Search known limits: stages over 50 records, shipment/custom without an RO don't show each other, stale card after Detach until retype, Attach doesn't rebuild RO items/totals (by design).

---

## 12. Search — refactor, inline Link/Unlink confirm, Auditor, UI/UX rounds (2026-12-08)

**Refactor.** `SearchService` / `SearchLinkService` moved into `app/Services/Search/` as a facade over `SearchRegistry`, `Support/SearchLabels`, `Chain/{ChainContext,ChainBuilder,LinkWalker}`, `HitFinder`, `ResultGrouper`, `HistoryFeed` (one registry + one walker shared; query budgets pinned: spotlight ≤ 39, chain ≤ 31). One master test `tests/Feature/Services/Search/SearchSubsystemTest.php`. New doc `app/Services/Search/searchPattern.md` (authoritative). `SearchController` and `SsoTokenService` cleaned up (**sync `SsoTokenService` to Fateh and porterra-lite**).

**Inline Link/Unlink.** "Link" on indirect PR/PI/PO chain cards, with a two-click confirm on Link and Unlink (4 s timer, Enter-repeat and double-click guards); a soft-deleted status no longer makes Link appear.

**Search Auditor** (`app/Services/Search/SearchAuditor.php`, `GET /api/search/audit?check=`, gate `registered_order.edit`, no new permission/table/job/cache): checks `indirect` / `orphan` / `mismatch`, scanned segment by segment (keyset, bounded queries per segment: orphan 7/5/5, mismatch 13, indirect 17), latest 30 newest-first (`ROW_CAP` = `DETAIL_CAP` = 30), `limit`, `created`, orphan `register_url`, mismatch `diffs` with company/currency names (batched lookup).

**UI/UX.** "Search | Audit" switch on the input row (Audit lit only while the audit list shows; an open chain lights Search); wide chain-style cards, orphan grouped by type; strips open the order's chain; last-opened card marked like the chain (ring + eye badge); Refresh; remembered check (`localStorage search_audit_check`); one compact plain-language hint paragraph (what it finds, what to do, latest-30 note); summary line; friendly empty state. From bug hunts: failed Link refreshes the chain and shows the message, spotlight error state with retry, trimmed-query guard, hidden-card arrow-key fix, Space-stop on Register link, `NO_*` reset constants + shared `arm()` in `search.js`.

**Verification.** Final targeted runs green: SearchSubsystemTest 90, SearchControllerTest 67, LandingPage 43, vitest `search.test.js` 77, LangKeyIntegrity 2 (fr `search_audit_btn` set to "Contrôle" because it must differ from en); `npm run build` OK. Two external reviews, three cold reviews and a Fable final review triaged.

**Accepted limits (documented in `searchPattern.md`):** a flagged record beyond the chain's 50-per-stage cap is not shown when its order opens; newer orphans behind a full segment can be skipped (bounded recent sample); one order with thousands of links is read fully before the 30-record slice; indirect children are depth-2 only; Open & Edit on view-only orphan chains answers 403; audit `url` not edit-gated (parity with spotlight/chain); a deleted currency/seller shows `#id` (same as the chain).

**Open:** layout and `scrollIntoView` not checked in a browser by Claude (extension not connected); a selective `search.js` refactor from the owner's paste was applied only partly (`NO_*`, `arm()`, `getChain`) — `memoize`, frozen arrays and closure fields were deliberately skipped.

Docs updated: `searchPattern.md`, `servicesPattern.md`, `scriptPattern.md`, `viewsPattern.md`, `tests/testPattern.md`, `CLAUDE.md` (HTTP-surface line).

---

## 13. Audit moved to its own landing tab (2026-12-08)

**What users see:** a new header tab «Audit» right after Search (only for users with registered-order edit + view, same gate as the endpoint). The tab is display-only: it shows the audit list; clicking a header/strip puts that record's identifier in the Search box, loads its chain and switches to the Search tab (Search lit, as before). Back/Escape from that chain stays in Search. The old in-input "Search | Audit" switch is gone.

**How (no new component, route or permission):** Search and Audit share the ONE mounted Livewire/Alpine Search component (wrapper `x-show` = search || audit); the input row is hidden on the Audit tab; a `$watch('activeTab')` in the component's `x-init` (rendered only when `canAudit`) opens the audit / runs `leaveAudit()`; `openAuditRow()` dispatches `lp-tab` → the landing root sets `activeTab`. Transitions are enter-only opacity fades (no layout jump).

**Files:** `landing-page.blade.php` (`$auditVisible`, wrapper `x-show`, `@lp-tab`), `landing-page/header.blade.php` (Audit tab + `data-tab` on every tab), `livewire/landing-page/search.blade.php`, `alpine/components/landing-page.js` (saved tab falls back to `workflow` when its header button is absent — also fixes a hidden Needs-attention tab), `alpine/components/search.js`, `tests/Feature/Livewire/LandingPageAttentionTest.php` (tab order anchored on `data-tab`, Audit tab hidden without access).

**Review findings applied** (fresh `claude-reviewer` ×2 + the owner's two pasted reviews):
- queued debounced search no longer replaces the Audit panel or closes an opened finding (`runTyped()` / `_pendingInput`, `performSearch` returns while `auditOpen`);
- opening an audit record clears the previous results (Back never shows another query's hits); returning to Search after an Audit round trip re-runs the spotlight (`leaveAudit()`), no false «No results»;
- the «last opened» ring/badge survives the tab hop (`closeAudit(true)`);
- no audit request for a user who lost access (`x-init` only under `canAudit`); a 403 shows «unavailable», not a dead Retry;
- spotlight empty/error/hint lines hide while a chain is open; a successful Link/Unlink refreshes the visible spotlight query (or flags it stale so Back re-runs it) without wiping a newer search; a failed chain refresh disables Link; a response without `anchor` (archived/unviewable record) shows the chain error state and hides «Open & Edit» while a pipeline-less record (Product) stays fine; `summary().consistent` uses the API's `truncated` flag; a 403 on the audit shows `search_audit_forbidden`; fr `search_audit_btn` restored to «Contrôle» (it had reverted to «Audit»).

**Pre-existing, not from this work:** `LangKeyIntegrityTest` still fails on three fr `app_features` tags (`Configuration`, `Collaboration`, `Exports`) from the owner's terminology pass.

**Not done (need a backend decision):** (a) Audit's mismatch check covers only direct PI/PO while the chain also compares bank profile/shipment/custom — widen `SearchAuditor` or state the scope in the hint; (b) Audit lists indirect children whose status is not linkable (e.g. Draft PO) but the chain hides Link — return a per-child `linkable` flag and show a muted reason; (c) the 50-per-stage chain cap can hide the flagged record — reserve a slot for the clicked audit record in `LinkWalker`; (d) opening Audit from inside a chain discards that chain (the panel needs `selectedResult === null`); (e) the «last opened» marker stays on the first row after navigating through an «also in» chip; (f) Escape on the Audit list works only while focus is inside the component; (g) dead code left: `toggleAudit`, the `markAuditStale` branch in `link()`, the duplicate inner Escape handler, unused lang key `search_mode_search`.

**Tests/docs:** `search.test.js` 84 passed (new: click-to-Search, queued search vs Audit and vs a finding, marker kept on tab leave, round-trip re-search, 403, empty chain / failed refresh / truncated summary); `LandingPageAttentionTest` 43 passed; `npm run build` OK. Docs: `viewsPattern.md`, `scriptPattern.md` (§3, §6 incl. "Audit-hop hardening", §8 `lp-tab`), `searchPattern.md`.

**Open:** not seen in a browser (RTL, dark, narrow widths, fade); the «Not done» list awaits owner decisions.

---

## 11. Changed in the same window but NOT Claude's work (owner / tooling)

Listed for completeness; Claude did not author or review these beyond syntax/lang-parity checks.
- Terminology standardization: ~61 files under `lang/{en,fa,fr}/` (`resources/*`, `deskReference/*`, `errors/*`, `resources/report/guide_*`, `lang/vendor/filament-actions/*/attach.php|detach.php`).
- SSO work: `app/Http/Controllers/SsoReceiveController.php`, `app/Services/SsoTokenService.php`, `config/sso.php`, `resources/views/sso/denied.blade.php`, `tests/Feature/Http/SsoReceiveTest.php` (new, untracked).
- Contract-column work and exporters: `app/Filament/Resources/Operational/*/Exports/*Exporter.php`, parts of the `Traits/Table.php`/`Form.php` files, `app/Filament/Traits/HasStatusWorkflow.php`, `app/Models/Traits/Payment/HasTargetableDisplay.php`, `app/Providers/Filament/DashboardPanelProvider.php`, `resources/css/fi-custom.css`, `resources/css/stylesPattern.md`.
- Generated/tooling: `public/css|js|fonts/filament/**`, `public/*/ysfkaya/*`, `public/*/mokhosh/*` (published assets), `.claude/hooks/.state/*`, `.claude/review.log`, `.idea/workspace.xml`, `.phpunit.result.cache`, `app.zip`.
