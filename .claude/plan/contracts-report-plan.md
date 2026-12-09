# Contracts report — plan draft (to be enriched with Fable after the Search build)

Status: DRAFT, nothing built. Depends on the landing-page Search/chain rework (phase 1: Slice A backend + Slice B frontend) being reviewed and green first.
Visual spec for the Search side: `search-chain-mockup.html` (project root). Permission SQL: `permission-detach-links.sql` (phase 2 of Search, not this report).

## Goal
One read-only report that answers, for managers: where is each person's work, which deals are not progressing, and what blocks them. Search finds one deal; this report looks across all deals.

## Placement (owner decision)
A new "Contracts" tab on the Dashboard page, directly after the Calendar tab (one new entry in `Dashboard::TABS`, full-width, single table widget, filters in the standard toolbar like `CalendarDayWidget`). Must load lazily (only when the tab is opened) so the dashboard stays fast, and the tab is hidden for users without access. Query logic lives in a service (like `CalendarBoard`), the widget only displays. Governing docs: `app/Filament/Widgets/widgetsPattern.md` (Calendar tab section), `calendarPattern.md` §9/§14.

## Page (read-only table, nothing is saved, no row actions)
- One row per RO deal (a contract can span several ROs, so contract is a column, not the row key).
- Columns: contract no, the 8 stage pills (PR, PI, PO, RO, BankProfile, Payment, Shipment, Custom; status pill, grey dash if empty, count if several), top-3 contributors with counts, worst blocker pill. Toggleable: days in stage, last change, currency, seller.
- Top strip of clickable counts (open, stuck, overdue, inconsistent, no RO); each count applies a filter.
- Row click opens that deal's pipeline (same as Search). Export mirrors the table.

## Everything is a manager filter, nothing hard-coded
Filters live in the page URL (bookmarkable/shareable). No settings table, no writes.
- Stuck: "in current status for at least N days" + optional status picker. Presets 7/14/30/custom. Records at a final status are never stuck. Replaces per-stage thresholds.
- Blocker chips (on/off): stuck, missing next step, overdue, inconsistent, incomplete data.
- Contributor ranking switch: by status changes (default) or by all edits. System/import edits (no causer) are hidden from contributors.
- Other: user + role (lead or contributor), stage, "not fully done" (default on), date range. Rare ones under "More filters".
- Defaults: 14 days; blockers on = stuck, missing next step, overdue, inconsistent (incomplete data off); sorted by days stuck desc.

## Contributors (the "responsible persons")
Creator (`user_id`) plus everyone who edited any record in the deal pipeline, ranked by change count from the activity log (`LogsAudit`, `AuditChanges::LOG_NAME`) and status history. Same creator and editor = one person. Top 3 shown with counts.

## Blockers (all derived at read time, no new fields)
1. Stuck: days since last status change (StatusHistory; ProformaInvoice has LogsAudit but NOT TracksStatusHistory, so PI uses the activity log).
2. Missing next step: RO without PO, PO without payment, paid without shipment.
3. Overdue: past due/ETA date; only where the record has such a date (otherwise say so, do not hide the row).
4. Inconsistent: contract/currency/seller mismatch vs the RO baseline (same pure function as Search).
5. Incomplete data: missing party/currency (existing `RegisteredOrderChecks` / `RequesterChecks` hold `missing_party`, `missing_currency`, `unit_mismatch`).
6. Unregistered: records with no RO ("Not registered yet").

## Visibility (open for the PM)
Proposal: managers see everyone; others see only deals where they are a contributor; contributor counts need the audit permission (names only without it).

## Build order
1. Search rework (running/in review) — produces pipeline derivation, mismatch flags, history.
2. One shared service function: pipeline + stages + contributors + blockers for MANY deals (grouped queries, never per-deal).
3. The Contracts tab on the Dashboard (after Calendar) + a small "Stuck N days" pill on Search deal cards using the same rule.
4. Later only if asked: a "blocked because..." note field, saved views, alerts.

## Facts to rely on / not verified
- Contract number columns: `contract_no` on PI, RO, Shipment, Custom only; PR/PO/BankProfile/Payment get the contract through the RO.
- Link edges: six pivots (3 direct PI-PR/PI-PO/PO-PR, 3 RO edges); BankProfile/Shipment/Custom/RO items via hard `registered_order_id`; Payment via morph `targetable`.
- Reports engine already exists (`app/Services/Reports`, seven reports, `ReportStages` single source for stage names/order, `RequesterChecks`). NOT yet checked: whether an existing Requester report already covers per-user progress (extend, do not duplicate).
- Production is MySQL 8.0.29, dev 5.7: portable SQL only.
- NOT verified: that every model writes to the activity log; activity-log/status-history indexes on production (`SHOW INDEX`); due/ETA date availability per stage.

## Questions for Fable
1. Smallest shared-function design that serves both Search and this report (one grouped query set, query budget, index needs).
2. How to compute "days in current status" and contributor ranking without per-deal queries on MySQL 5.7/8.
3. Which parts of the existing Reports engine (builders, filters, export, check registry, cache invalidation) to reuse so this is a thin page.
4. What to cut from this plan to keep it light; edge cases (deal with 2 ROs, trashed records, permission-hidden stages, huge deal counts, pagination).
5. Test plan per the three-layer mirrored convention.
