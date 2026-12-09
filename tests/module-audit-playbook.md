Entry point for "audit module X" with no further hand-holding. Read this file fully before touching any module below — it tells you exactly what "done" means and where to look for each sub-task. It doesn't repeat conventions already written elsewhere; it orchestrates them. Where this file conflicts with a doc it points to, the pointed-to doc wins (it's the deeper source).

## 0. Status — check this first, don't ask the user "which module"

**This table is a frozen snapshot (2026-10-03) — it is a claim, not a fact. Re-run the verification block below yourself before acting on any row; don't trust the ✅/❌ marks just because they're written down.**

### Verification block — run this, don't eyeball the source

```bash
# Resource/Model test-method counts (thin baseline vs. real audit — anything under ~15/~10 is a baseline, not a finished audit)
for m in PurchaseRequest ProformaInvoice RegisteredOrder PurchaseOrder BankProfile Payment Shipment Custom Correspondence Department Status; do
  r=$(grep -c "public function test_" "tests/Feature/Filament/${m}ResourceTest.php" 2>/dev/null || echo "MISSING")
  mo=$(grep -c "public function test_" "tests/Feature/Models/${m}ModelTest.php" 2>/dev/null || echo "none")
  echo "$m : resource=$r model=$mo"
done

# Exporter shape — a native Filament Exporter (old/unconverted) vs. the shared write()-based class (converted)
for f in app/Filament/Resources/Operational/*/Exports/*.php; do
  shape=$(grep -qE "extends\s+Exporter\b" "$f" && echo "NATIVE (needs conversion)" || (grep -q "function write(" "$f" && echo "converted" || echo "unknown — read it"))
  echo "$f : $shape"
done

# Importer existence per module (absence is only a gap if §3's decision logic says this module should have one)
ls app/Filament/Resources/Operational/*/Imports/*.php 2>/dev/null

# EAV search wiring — root resources live directly under Resources/, NOT under Resources/Operational/
for f in app/Filament/Resources/*Resource.php; do
  grep -q "withExtraAttributesSearch" "$f" && echo "$f : EAV-wired" || echo "$f : not wired"
done
```

If any row's result disagrees with the table below, **the live command output is correct and this table is stale** — update the table in the same edit (don't just act on the fresh numbers and leave the table lying to the next session).

**The EAV-wiring check is a signal, not a verdict** — "not wired" is only a real bug for a module whose resource actually exposes EAV/`extraAttributes` search as a feature (confirmed so far: the big-5 operational pipeline resources — PR/PI/RO/PO/BankProfile — are wired; everything else currently shows "not wired," including most Master Data resources, which may legitimately not need it). Read `app/Filament/filamentPattern.md`'s EAV section before treating any "not wired" result as a fix-it item.

**Already re-run once (2026-10-05) — real findings folded into the table below:** `CustomExporter.php`, `ShipmentExporter.php`, and `TargetExporter.php` are still the NATIVE (unconverted) Filament `Exporter` shape — the same drift class fixed on Purchase Order and, as of 2026-10-04, on Payment. Flag this explicitly in Step 2 of whichever module you audit next; don't rediscover it from scratch.

**Cross-cutting test lanes closed 2026-10-06 (not per-module, so not in the table):** all 17 `app/Services/*` classes now have a mirrored test file (the 14 previously-untested ones — SmartCacheManager, NotificationEvaluator, PersianCalendar, DashboardStats, AnalyticsService, the Search subsystem (now `tests/Feature/Services/Search/SearchSubsystemTest.php`), WorkspaceSearchService, Country, GreetingService, ExceptionPresenter, FileUploadManager, DocChecklistMatcher, DeskReferenceGroups, InvoicePdfService — written 2026-10-06, 89 tests; PermissionLabeler/StatusWorkflow/Imports already had theirs), and all 23 Job classes are mirrored in `tests/Feature/Jobs/` (re-verified 2026-10-08; the five export jobs added 2026-10-07 got theirs 2026-10-08, including failure-path coverage) (the last 4 — `ExportPurchaseOrders`/`ExportPayments`/`ExportShipments`/`ExportCustoms` — written 2026-10-06, 20 tests; the older export job tests still cover the success path only, see `app/Jobs/jobsPattern.md`).

| Module | Resource tests | Model tests | Exporter converted? | Importer built? | Ideator pass done? | Status |
|---|---|---|---|---|---|---|
| Purchase Request | ✅ full | ✅ full | ✅ | ✅ (+ item importer) | ✅ | **Done** |
| Proforma Invoice | ✅ full | ✅ full | ✅ | ✅ (+ item importer) | ✅ | **Done** |
| Registered Order | ✅ full | ✅ full | ✅ | ✅ (+ item importer) | ✅ | **Done** |
| Purchase Order | ✅ 61 tests | ✅ 10 tests | ✅ (rewritten from native `Exporter` 2026-10-03) | ✅ (+ item importer, 2026-10-03) | ✅ (3/3 ideas accepted + shipped) | **Done** |
| BankProfile | ✅ 53 tests | ✅ 28 tests | ✅ | ✅ | ✅ | **Done** |
| Department (Master) | ✅ 20 tests | ✅ 9 tests | n/a (master data, no exporter) | n/a | ✅ | **Done** |
| Status (Master) | ✅ 43 tests (grown from 11, 2026-10-06 full build) | ✅ dedicated `StatusModelTest` added 2026-10-06 (StatusFinder, scopeSearchStatus word-expansion, consumer relations, Observer→SmartCacheManager invalidation) — previously folded into Observer coverage only | ✅ converted 2026-10-06 from NATIVE to the shared flat `write()` shape, `getExportBulkAction()`/`ExportStatuses` job | **Deliberately none** — referenced everywhere, `StatusObserver` invalidates `SmartCacheManager`/`StatusWorkflow` caches on every save, bad bulk upload has wide blast radius for unclear benefit (settled, see §4) | ✅ self-performed 2026-10-06 (no Agent tool in that build's harness), 3 ranked ideas, **all 3 approved by the user, build in progress** (separate agent dispatched): (1) stage-order gap/duplicate indicator — `StatusWorkflow::nextFor()` silently truncates the approval chain on a collision/gap; (2) zero-approved-users warning — a `requires_approval` status with nobody holding its `approval_permission` is permanently unreachable with no signal; (3) typo-collision warning on free-typed custom `type`/`english_type` values | **Export/test lane done and merged.** Ideation build in progress — not yet landed. |
| Correspondence | 41 tests | 15 tests | ✅ converted | **Deliberately none** — settled decision, keeps export parity with PR/PI/RO/BankProfile but gets no bulk import (see §4 below, don't re-propose) | ✅ shipped (unread badge, reply pre-fill, bulk mark-read, CC-name warning, History tab — see tests/log/correspondence.md) | **Likely near-done — EAV search check shows "not wired" (may be a non-issue, see §0's EAV caveat before treating as a bug) + run the ideator pass before marking done** |
| Payment | ✅ 68 tests (2026-10-04) | ✅ 18 tests (2026-10-04) | ✅ converted 2026-10-04 (flat `write()`, mirrors BankProfile; reviewer fixed a CSV formula-injection gap on `account_no`/`swift`/`iban` + an N+1 on the morphed `targetable` eager load) | ✅ built 2026-10-04 — first module to resolve a polymorphic `targetable` on import, see importsPattern.md's new Payment section | ✅ 4 ideas relayed 2026-10-04, all 4 accepted + built (auto-fill on target pick, duplicate-payment warning, total-mismatch badge, IBAN-changed hint) | **Done** — manual browser QA cleared 2026-10-04 (`tests/qa-findings.json`), changelog updated (`tests/log/payment.md`). Open, non-blocking: `Enums/Target.php`'s dead BankProfile-target vestige, user's call pending. |
| Shipment | ✅ 68 tests | ✅ 14 tests | ✅ converted 2026-10-05 (mirrors RegisteredOrder/Payment; 2 sibling RMs repointed) | ✅ built 2026-10-05 — flat (no item rows; `contract_no` fallback derives from the linked RegisteredOrder) | ✅ 4/4 ideas accepted + built 2026-10-05 (overdue badge+filter, docs-progress badge, container/operation/doc status columns, BL-number duplicate warning) | **Audit + enhancements done (both reviewed, 1 flaky-test fix + 2 boundary tests applied) — pending browser QA + changelog** |
| Custom | ✅ 49 tests | ✅ 20 tests | ✅ converted 2026-10-05 (preserved the `"CustomsClearance-"` filename convention; 2 sibling RMs repointed) | ✅ built 2026-10-05 — flat; `registered_order_id`/`contract_no` deliberately NOT importable, derived from the matched Shipment | ✅ 4/4 ideas accepted + built 2026-10-05 (open-exposure flag, clearance-aging indicator, conditional percentage-only fields, declaration-no uniqueness) | **Audit + enhancements done (both reviewed, 1 type-hint fix applied) — pending browser QA + changelog**. Real bug fixed in-pass: `clearance_type` vocabulary mismatch (Table/Infolist/Filters hardcoded a vocabulary that never matched any saved row). |
| Product (Master) | ✅ 49 tests | ✅ 14 tests | ✅ converted from NATIVE to flat `write()` shape, no item-row split (`specifications` capped at `maxItems(1)`) | ✅ create-only, rejects a duplicate `code` instead of updating (deliberate deviation from the standard match-then-update flow, matches the live form's own `->unique()` validation — see §4) | ✅ 4/4 ideas built 2026-10-06 (fix `import_licenses` is_string→is_array display bug, normalize inquiry-code trim/case, trashed-code restore detection, Customs-ready badge+filter), plus landed outside the agent: `getInquiryCodeField()`/`getExistingProductDetails()`/`getNotFoundConfirmation()` duplicate-check UX rebuild, `add_specification_button`/`add_extra_field_button` lang-key split, use-case-framed helper text on `attributes`/`extra` fields | **Done** — merged, tests green. Real pre-existing bug fixed: `Repeater::defaultItems(0)` + `specificationHasData()` blank-specification guard — every create was silently writing an empty `product_specifications` row (see `filamentPattern.md`'s Repeater-default-items gotcha). |
| Category (Master) | ✅ 34 tests | ✅ 21 tests | ✅ converted from NATIVE to flat `write()` shape | ✅ create-only, rejects a duplicate `slug` (computed from `english_name` the same way `HasSlug`'s boot hook does, since `slug` itself is never user input) instead of updating; `level` is derived server-side from `parent_id` (`parent.level + 1`, or `0` if root) and excluded from the CSV entirely — a deliberate risk-reduction call, since the live form lets a human free-type `level` with no cross-check, but bulk import must not | ✅ 3/4 ideas built 2026-10-06: (1) **real data-integrity fix, not just UX** — cycle guard on the parent picker, since nothing currently stopped setting a category as its own descendant's parent; (2) block delete when children/products exist; (3) `level` auto-suggest from parent, non-forcing; breadcrumb display (4) rejected as a UI change, scaled back to plain helper-text only | **Done** — merged, tests green. Real pre-existing bug fixed: `CategoryObserver::syncClosure()` only relinked the reparented category itself on `updated()`, never its own descendants — reparenting any non-leaf category left its children's closure rows pointing at the stale old ancestor chain, silently corrupting the hierarchy (found by independent review, fixed in `app/Observers/CategoryObserver.php`, see `observersPattern.md`). Two new permanent regression tests added. |
| Bank (Master) | ✅ 34 tests | ✅ 2 tests (written by the user) | ✅ converted from NATIVE to flat `write()` shape | ✅ create-only, rejects a duplicate `english_name` AND `name` (dual-check; same policy as Product/Category, both columns `->unique()` on the live form) | ✅ 2/2 built 2026-10-06 (combined pass with Status): `HasUsageGuard` wired — warn/block deactivating/deleting a Bank still referenced by BankProfile/Payment; tooltip on the truncated description column | **Done** — merged, tests green. No pre-existing bug found specific to Bank itself; did surface and fix a stale doc claim (`filamentPattern.md` wrongly said import belongs in `table()->toolbarActions()` — corrected to the real `getHeaderActions()` convention). |
| Currency (Master) | ✅ 36 tests | ✅ 8 tests | ✅ converted from NATIVE to flat `write()` shape | ✅ create-only, rejects a duplicate `english_name` AND a duplicate `name` (dual-check, matches Bank) | ✅ 3/3 ideas built 2026-10-06: `HasUsageGuard` wired (`usageRelations()` across all 7 currency-referencing relations — ProformaInvoice main/secondary, BankProfile requested/purchased, Payment, PurchaseOrder, RegisteredOrder — 5 of which were newly added to `app/Models/Traits/Currency/Relationships.php`), an "In Use" table column, and an "In Use"/"Unused" ternary filter | **Done** — build + independent review (GO, 2 small fixes applied) + merge, all on master, tests green. Foundational FK target of BankProfile/Payment/ProformaInvoice/etc., treated with the same strictness as Product/Category. |
| Company (Master) | ✅ 45 tests | ✅ 10 tests (incl. a new relation-coverage test added at merge time — the build had none) | ✅ converted from NATIVE to flat `write()` shape | ✅ create-only, rejects a duplicate `english_name` | ✅ done 2026-10-06 (combined with Bank): (1) `HasUsageGuard` wired — warn/block deactivating or deleting a Company still referenced by ProformaInvoice/PurchaseOrder/RegisteredOrder (seller+buyer each)/Payment (payor+payee)/BankProfile/Shipment (10 relations total, all newly added to `app/Models/Traits/Company/Relationships.php`); (2) no-`types`-assigned badge+filter; (3) tooltip on the truncated description column | **Done** — build, independent review (GO), merged into master, tests green (45 Resource + 10 Model), no regressions on Bank/Currency. Form UI restructured into General/Classification tabs. |
| EntityAttribute, Permission, Role, Target (Master/Operational) | ✅ merged to master 2026-10-07 (pulled in from the parked worktree, fixed/extended against this session's QA-driven bug fixes, all green) | ✅ all written by the user 2026-10-06 | Permission/Role/Target converted from native to the shared flat `write()` shape + queued job this session (2026-10-07, QA-driven — none of these three had an exporter wired before) | **Deliberately none for any of these four** — settled 2026-10-06, see §4 | ✅ 2026-10-08 — ideas built (Permission: delete guard, direct-users viewer, "not granted" filter; Role: delete guard, Duplicate, grouped permissions viewer; EntityAttribute: owner link, key badge, cached filters; Target: progress column, overlap guard, "ended still active" filter, year prefill; NotificationSetting: required recipients, no per-row lookups, "My Notifications" filter; User: safer bulk Deactivate, stale-login column+filter, dimmed inactive rows); independent review done, 6 fixes applied, browser QA cleared 2026-10-08 | **Resource-test + exporter lanes done for these four.** Browser QA pass completed 2026-10-07 (see `tests/qa-findings.json`) found and fixed: Role's missing `Str` import (crashed grouping/edit/view-close), User's Closure-as-string filter bug (not User — see its own row), Permission's search/validation gaps, Target's bad heroicon name + untranslated-metric accessor bug + no bulk activate/deactivate, and an app-wide ViewAction-footer authorization gap (Delete/Create/Edit buttons not matching what each table actually offers — see `app_wide_view_modal_footer_sync` in qa-findings.json). EntityAttribute's total lack of permission gating (no `HasResourcePermissions`, no seeded permissions) was investigated and resolved 2026-10-07: deliberately left open to every authenticated user, no permission gate — same final policy as NotificationSetting (view/create/edit open to all; only create/edit are additionally denied via `getCreateAuthorizationResponse()`/`getEditAuthorizationResponse()` since EntityAttribute is meant as a read/reference surface, not a Spatie-gated one). Also rebuilt its infolist value renderer into a labelled key/value HTML view (was raw unreadable JSON) and added a toggleable-off-by-default `showId()` table column. Ideator pass still pending for all four. |
| NotificationSetting, User (Master) | Both: ✅ merged to master 2026-10-07 (pulled in + extended) | ✅ written by the user 2026-10-06 | Both converted from NATIVE to the shared flat `write()` shape + queued job 2026-10-07 — `NotificationSettingExporter`/`ExportNotificationSettings` (built by a dedicated QA-fix agent) and `UserExporter`/`ExportUsers` (closing out the parked branch) | **Deliberately none for either** — settled 2026-10-06, see §4 | ✅ 2026-10-08 — ideas built (Permission: delete guard, direct-users viewer, "not granted" filter; Role: delete guard, Duplicate, grouped permissions viewer; EntityAttribute: owner link, key badge, cached filters; Target: progress column, overlap guard, "ended still active" filter, year prefill; NotificationSetting: required recipients, no per-row lookups, "My Notifications" filter; User: safer bulk Deactivate, stale-login column+filter, dimmed inactive rows); independent review done, 6 fixes applied, browser QA cleared 2026-10-08 | **User: QA-driven fixes merged 2026-10-07** — department filter (Closure-as-string bug), no phone format validation, status had no default, form reorganized into General/Details tabs, Delete button wrongly reachable via the global ViewAction footer, added status-column-based bulk Activate/Deactivate, exporter conversion. **NotificationSetting: QA-driven fixes merged 2026-10-07** — table-name localization, sort crash on a non-column accessor, required notification_type/tables/actions validation, ownership-scoped delete (final shape: open to all authenticated users, no permission gate anywhere except Delete, which is restricted to the record's creator/recipient — a same-day role-gating attempt was tried and explicitly reverted), exporter added. |

**Resolved 2026-10-08:** shared `HandleActivation` bulk Activate/Deactivate (Bank, Company, Currency, Department) and the User/Target copies now require `canEditAny()` — view-only users no longer see them. Browser QA (Step 7) cleared by the user 2026-10-08 for EntityAttribute, Permission, Role, Target, NotificationSetting, User; changelogs (Step 8) written.

### Change index — 2026-10-08 UX wave (EntityAttribute, Permission, Role, Target, NotificationSetting, User)

**New features**
- Permission: users-with-this-permission in the view modal; "Not granted to anyone" filter.
- Role: Duplicate action (`_copy`, no users); permissions grouped by module in the view modal.
- EntityAttribute: `entity_id` links to the owner record; key shown as a badge.
- NotificationSetting: "My Notifications" filter (last in the list).
- Target: achieved-% progress column; "Ended, still active" filter (last in the list); year fills start/end dates.
- User: stale-login column + "No login in 30 days" filter; dimmed inactive rows (`.user-row-inactive`).

**Safety guards**
- Delete confirmations naming impact: Permission (roles + users), Role (users).
- Target: overlap guard on active targets; bulk Activate skips overlaps.
- User: bulk Deactivate confirms and skips yourself and `admin_junior`.
- NotificationSetting: recipients required, default to creator.
- Bulk Activate/Deactivate now require edit permission on the module — Bank, Company, Currency, Department (shared trait), User, Target.
- EntityAttribute owner link shown only if the viewer can edit the owner.

**Performance**
- NotificationSetting: no per-row recipient queries; user picker uses `pluck`.
- EntityAttribute: filter option lists cached 5 min + `EntityAttributeObserver` invalidation.

**Bug fixes found on the way**
- Role Duplicate: pre-check of the combined name (no 500 on a taken name).
- Mine filter: also matches string-stored recipient ids.
- Target: Jalali year bounds only for the `fa` locale; bulk Activate stamps `updated_by`.
- User: skipped-count excludes already-inactive users; Last Login no longer crashes on `null`.

**Tests (all in existing master files unless noted)**
- New tests for every item above; User's 2 skipped exporter tests replaced with real ones.
- New mirrored job tests: `ExportNotificationSettings/Permissions/Roles/Targets/Users` (23/23 jobs covered, failure path included).
- Model tests grown: Permission 1 → 10, EntityAttribute 4 → 13.
- Spot check: `--filter=ResourceTest` 1033 passed.

**Docs and logs**
- `tests/log/*` bullets for the six modules; `tests/qa-findings.json` (module sections + `app_wide_2026_10_08`).
- Pattern docs: `filamentPattern.md` §1.31, `stylesPattern.md`, `modelsPattern.md`, `jobsPattern.md`, `observersPattern.md`; this playbook's table.

**Data and housekeeping**
- Dev DB: removed 4 `finalcheck*` + 12 `probe`/odd junk roles and the 4 attached test users (they broke avatar rendering); 11 role-less probe users remain.
- Root: deleted `delete()`, `er.lock`, `composer.lock~`; emptied `storage/logs/laravel.log`; `.env` workers line commented out.
- Rejected/skipped: Permission raw-name-under-label; EntityAttribute group-by-type; NotificationSetting Replicate.

**Still open**
- Nothing committed yet (HEAD `a6a4c49`); Shipment/Custom rows above still say browser QA pending. The bulk Activate/Deactivate permission question is resolved (see above).

### Parked worktree — now fully consumed, kept for history only

`.claude/worktrees/agent-a5f81ad74b0cf6b52` (branch `worktree-agent-a5f81ad74b0cf6b52`, forked from `e4bc986`) held the original build of the 6 "Other Master Data" resources' export work, **safely committed to its own branch as of `dc6e0d5` (2026-10-06)**. **2026-10-07:** a user QA pass drove a bug-fix session that pulled the EntityAttribute/Permission/Role/Target/User/NotificationSetting resource test files out of this parked branch into master (adapted for real bugs the QA pass found, re-run green), and built real Permission/Role/Target/NotificationSetting/User exporters (the parked ones were used as a structural template only where one existed, not copied verbatim for Role/Permission since they didn't exist there). **User's exporter conversion — the one piece still exclusively on this branch — landed same day**, closing the branch out: nothing of its content remains unconsumed. Still pending the vendor-corruption investigation below if this worktree directory is ever reused; otherwise the branch is safe to delete once confirmed with the user.

**Next-session plan (user's own words, 2026-10-06):** the user will do a quick spot-check/QA pass on this worktree's work themselves first; a future AI session should then pick this back up, review what's there (treat it exactly like Company/Currency's review step — independent `claude-reviewer` pass before any merge, since it's never been reviewed), and implement it together with a fresh ideation pass, same as the rest of this wave. Read this file's own earlier sections (§7's dual-review flow, the Agent-pipeline policy in CLAUDE.md) before resuming — this row is a continuation point, not a finished deliverable.

### ⚠️ Vendor-corruption risk — extra attention required for any worktree-isolated agent

**Three separate incidents this session wiped the main checkout's `vendor/`/`public/build/` directories** while `isolation: "worktree"` subagents were running their own environment diagnostics (composer/npm bootstrapping inside their isolated worktree). All three were recovered cleanly (`composer install` → `npm run build` → `php artisan filament:assets`) with **zero loss of actual tracked source code** — git history was never touched, only git-ignored/reproducible build output. **The root mechanism was never conclusively identified** in any of the three occurrences — the leading theory is a subagent losing track of its own working directory across separate tool calls and running a destructive command (most likely `git clean` with the ignored-files flag) against the shared main tree instead of its isolated worktree, but this was never proven, only inferred from timing.

**Any future session dispatching a `claude-coder`/`claude-reviewer` agent with `isolation: "worktree"` should treat this as a live, unresolved risk**, not a closed incident:
- Prefer direct in-tree edits (no worktree) for small, well-specified, mechanical slices — this is what worked cleanly for Currency's final build this session.
- If a worktree genuinely needs isolation (parallel agents editing the same files), brief the agent explicitly to re-verify its working directory before every single destructive command (`git clean`, `rm`, `composer`/`npm` operations) — don't trust a single `pwd` check earlier in the same agent's run.
- After any worktree-isolated agent finishes, check `vendor/laravel/`'s file count and `public/build/manifest.json`'s existence in the MAIN tree before trusting the main app still works — this costs one `ls` and catches the failure mode immediately instead of discovering it later via a user-facing crash.

**Pipeline order to follow** (per `CLAUDE.md`'s Project Domain section): Purchase Request → Proforma Invoice → Registered Order → Purchase Order → Payment → Shipment → Custom → Correspondence/BankProfile (already done) → Master Data. Shipment and Custom have both now completed Steps 2–6 (architecture-drift fixed, tests grown, reviewed, ideated) — each is pending Step 7 (user's browser QA) + Step 8 (changelog) before being marked fully **Done**. **Two cross-cutting, not-yet-fixed gaps surfaced during this review pass** (CSV formula-injection escaping missing on exporters' `creator`/`updater` columns; a blank value on a strict-match NOT-NULL FK import column reaches the DB instead of being rejected cleanly) — see `app/Services/Imports/importsPattern.md`'s "Known gaps" section, affects multiple already-"Done" modules, not just these two. Master Data audits are next once QA clears both Shipment and Custom.

## 1. The per-module procedure — run every step, in order, for the module you're on

### Step 1 — Data
If the module's table is empty in the real dev MySQL DB, generate realistic mockup rows first (use the model's factory + relations; see how Purchase Order's mockup batch was built as the reference shape — check `git log --oneline -- database/factories` around 2026-10-03 if you need the exact script). Skip if rows already exist.

### Step 2 — Architecture-drift audit (do this BEFORE writing tests — tests should lock in correct behavior, not a bug)
Read the module's own `Resource.php` + its `Traits/{Form,Table,Infolist,Filters}.php` against `app/Filament/filamentPattern.md`'s canonical shape. Specifically check, because these exact gaps were found and fixed on Purchase Order and will likely recur:
- **Exporter shape**: is `Exports/<X>Exporter.php` still a native Filament `Exporter` (blob-column `getColumns()`/`getRecords()` shape), or already converted to the shared plain-class `write(Builder, string): int` shape (parent/item-row split, BOM, formula-escaping, Jalali dates, own `columnLabels()`)? Compare against `PurchaseOrderExporter.php` or `RegisteredOrderExporter.php` as the reference. If still native, convert it + add `app/Jobs/Export<X>s.php` mirroring `ExportRegisteredOrders.php`, and repoint every RelationManager that references the old `ExportBulkAction::make()->exporter(...)` to `<X>Resource::getExportBulkAction()`.
- **EAV search wiring**: does `getGloballySearchableAttributes()` call `withExtraAttributesSearch(...)`? Does the table's identifier column search also check `orWhereExtraAttributesMatch`? Purchase Order was missing this entirely before 2026-10-03 — check every remaining module for the same gap, it's a copy-paste-era omission, not module-specific.
- **`HasExtraAttributesManagement`**: is it in the Resource's (and every sibling RelationManager's) `use` list? Required the moment EAV search is wired into a shared table-column method those RMs also use.

### Step 3 — Bulk import decision (don't default to "build it," don't default to "skip it" — check)
Read `app/Services/Imports/importsPattern.md`'s "Settled policy" section first — if this module is already explicitly decided there (like Correspondence's "export yes, import no"), follow that, don't re-litigate. If it's silent on this module:
- A RelationManager-only child model never gets bulk import (industry-standard reason, see CLAUDE.md's Standing Gotchas — a RM has no way to scope an uploaded row to its specific owner).
- A top-level list-page resource with a parent+repeatable-child-items shape (check its `Form.php` for a `Repeater` on line items) is the shape the existing importer pipeline is built for — mirror `RegisteredOrderImporter.php` + `RegisteredOrderItemImporter.php` exactly: one `<X>Importer.php` (parent columns, identifier column, strict-match FKs, fallback dates/enums) + one `<X>ItemImporter.php` (child rows), plus a `storage/app/import-examples/<x>-filled-example.csv` with 2-3 items per group, using the project's real localized enum labels (not invented ones — a wrong label throws `GroupRowFailedException`).
- If the module has no repeatable child rows at all, it likely doesn't need the *Item importer half — check whether a single-level importer even makes sense for it before building one; if unsure whether to build any importer for this module at all, that's an architecturally significant call — follow CLAUDE.md's Complex lane (Fable 5 enrichment) rather than guessing silently.

### Step 4 — Tests (per `tests/testPattern.md` §1, the authoritative convention — don't duplicate what's written there)
Grow the existing `tests/Feature/Filament/<X>ResourceTest.php` and `tests/Feature/Models/<X>ModelTest.php` in place — never a companion file, even for import/export (see testPattern.md's explicit rule on this, it was violated once and reverted). Cover: permissions, list/search/EAV-search, every filter, create+validation, edit, infolist tabs, bulk actions, soft-delete, stacked-table, global-search, exporter round-trip, importer round-trip (success + at least one reject-path), and model-layer accessors/scopes/casts per the Model-layer bar in testPattern.md §2.

### Step 5 — Review
Spawn a `claude-reviewer` subagent (no model override) on the new/changed code — mandatory per CLAUDE.md's Review model, not optional for a Standard/Complex-lane change.

### Step 6 — Ideation
Spawn a `claude-ideator` subagent per `testPattern.md` §3b. It never implements — relay its ranked ideas to the user. An accepted idea re-enters the normal delegation flow (plan if non-trivial → code → test → review), it is not built inline during the ideation step.

### Step 7 — Manual browser QA
The user runs `tests/qa-checklist.html`'s 12-item checklist for this module in a real browser (this sandbox has no browser access). When they paste findings, record them into `tests/qa-findings.json` keyed by module+item code, including what's already fixed vs. still open. Act on anything actionable the same session.

### Step 8 — Changelog
Add one bullet per genuinely user-facing change (not test-only fixes, not refactors) to `tests/log/<module>.md`, written plainly per that file's convention (see `testPattern.md` §6) — only once the change is verified done, not while still in flight.

### Step 9 — Sync, then move on
All three lanes — tests+review, ideation, manual QA — finish before starting the next module (`testPattern.md` §3a). Update the status table in §0 of THIS file once a module is fully done, so the next session doesn't have to re-derive it.

## 2. File location map

| What you need | Where |
|---|---|
| Test-writing conventions, DB wiring, layer rules, trait-test-folder rule | `tests/testPattern.md` |
| Bulk-import pipeline architecture (column taxonomy, pre/post-save stages, settled per-module import decisions) | `app/Services/Imports/importsPattern.md` |
| Filament resource architecture, EAV, permissions, caching, the `FilamentViewActionDefaults`/other Configurators | `app/Filament/filamentPattern.md` |
| Manual browser QA checklist (published Artifact + source) | `tests/qa-checklist.html` |
| Raw QA investigation trail per module | `tests/qa-findings.json` |
| User-facing changelog per module | `tests/log/<module>.md` |
| Model trait composition, migrations | `app/Models/modelsPattern.md` |
| Services inventory | `app/Services/servicesPattern.md` |
| Full delegation-lane rules (Trivial/Standard/Complex, when Fable 5 is required) | `CLAUDE.md`'s "Agent pipeline policy" section |

## 3. Test-run discipline — don't re-derive this, just follow it

`testPattern.md` §3b (the one titled "Test-run discipline — settled protocol"): filtered single-method runs while iterating, the exact file(s) touched once at the end of a unit of work, full-suite only on explicit user request. Never a sweeping multi-module run as a self-invented "safety check."

## 4. Settled per-module decisions — don't re-ask the user these

- **Correspondence**: export yes (parity with PR/PI/RO/BankProfile), bulk import no — final, not a gap.
- **Department**: excluded from `HasReliableCodeGeneration` (no auto-generated identifier column needing the race-condition fix).
- **TargetResource**: Master-shaped (single `ManageTargets` page) but its folder lives under `Operational/`, not `Master/` — a naming mismatch, not a bug, don't "fix" the folder location.
- **RelationManager child models** (Attachment, the `*Item` models, Specification, CorrespondenceRecipient): never get bulk import, inherit their parent's permission, never get their own `{child}.{action}` seeder rows.
- **No bulk import, decided 2026-10-06 — Permission, Role, Target, EntityAttribute, NotificationSetting, User, Status** (alongside Correspondence above — 8 total). Permission/Role/EntityAttribute have no reason to re-litigate: no `CreateAction` exists on any of the three, so there's nothing to import into. Target, NotificationSetting, User, and Status DO have a real Create action — their exclusion is a judgment call, not a structural fact, each for its own reason: Target has no unique constraint at all so a generic importer would need a from-scratch dedup design for no clear payoff; NotificationSetting is per-user config, not shared reference data; User is a different risk class entirely (bulk account creation touches auth/password/role assignment); Status is referenced everywhere and `StatusObserver` invalidates `SmartCacheManager`/`StatusWorkflow` caches on save, so a bad bulk upload has wide blast radius for unclear benefit. All eight still get export where one doesn't already exist.
- **A flat Master Data resource whose live form enforces real `->unique()` validation on its identifying column(s) (with no resubmission-as-update path — editing only ever happens through the Edit action) gets a CREATE-ONLY importer that REJECTS a matching row instead of updating it.** This is a deliberate deviation from the standard `ImportDefaults::resolveRecord()` match-then-update flow BankProfile/Department/Payment/Shipment use — override `resolveRecord()` directly to throw `RowImportFailedException` on a match rather than returning the existing record. Confirmed 2026-10-06 on Product (`code`), Category (computed `slug`, since `slug` itself is never user input — matched via `Str::slug($english_name)`), Bank (`english_name`), Currency (`english_name`); same policy will apply to Company (`name`/`english_name`, both `->unique()`) when its importer is built. Don't re-ask per module — check whether the live form's identifying field(s) carry a real `->unique()` rule with no update-via-resubmission UX; if so, this is the policy, not the generic match-or-create one.
- **Category's `level` column is derived server-side from the resolved `parent_id` on import (`parent.level + 1`, or `0` if root) — never read from the CSV, never a template column.** The live form lets a human free-type `level` with no cross-check against `parent_id` (an acceptable single-record risk), but a bulk import multiplies one bad value across many rows with no error ever thrown, silently corrupting hierarchy-depth data. Decided 2026-10-06 specifically to minimize that blast radius — don't relax this to a plain passthrough column even if it would simplify the importer.
