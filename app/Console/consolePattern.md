Verified against source on branch `master` (2026-10-19). Home of the project's Artisan commands; tests mirror them in `tests/Feature/Console/` (`tests/testPattern.md` §1).

# Console commands

Commands in `app/Console/Commands/` are auto-discovered by Laravel 12 (no registration). They are one-shot data tools, not schedulers: nothing here is scheduled.

## Conventions

- Signature `{domain}:{verb}-{object}`, options kebab-case. Every command that writes has `--dry-run` (report only, write nothing); every command that removes or rewrites source data has a separate opt-in flag (`--prune`) that only acts on rows the same run has verified.
- Idempotent by design: a re-run must not duplicate or overwrite rows already migrated.
- Row-level writes in a `DB::transaction`; bulk side effects that must not create audit/stamp noise go through `->toBase()->update()`.
- Ends with a summary table (counts per outcome); no row dumps.
- Zero comments, small methods, Eloquent/Query Builder only.

## Current commands

None. `shipments:backfill-invoice-items` (legacy `commercial_invoice` JSON items → `shipment_items`) ran on production on 2026-10-23 (6 shipments, 6 lines, `--prune` applied) and was removed; recover it from git history if a pre-backfill database backup is ever restored.
