# Quality gates
## Per task
Inspect diff; add acceptance and negative tests. Run targeted Pest tests (actual Composer script names established at bootstrap), Pint check on changed files, relevant Larastan checks. Shared code changes require all affected tests, not just nearest test. Record exact commands, exit status and counts in PROGRESS.md. No fake pass or skipped required test. Keep commits scoped.

## Phase boundary
Full test suite, full Pint check, full Larastan, Composer validate, architecture tests, migration smoke test as relevant. CI must test PHP 8.4 and additional versions only if claimed; verify Laravel/Filament version matrix before publishing. SQLite fast suite plus real MySQL/MariaDB integration jobs for locking, constraints and reports. Do not rely on SQLite for concurrency proof. Use deterministic clocks and fixtures. No blanket baseline additions to conceal errors.

## Release
Clean host installation with and without Filament, documented Composer constraints, package discovery, publish config, migrations, plugin registration, role setup, timer/entry/approval/report/export end-to-end. Upgrade from previous tagged release if exists. Dependency audit (`composer audit`), verify no secrets, review security and license, changelog and semver. Manual mobile/desktop UX review and accessibility checks. Real engine concurrency test using separate connections/processes, not sequential calls. Verify exported XLSX/PDF totals and data isolation. Confirm production assumptions with owner. No release until gates green; no automatic publish/deploy.

## Test matrix
Manual: validation, assignment, archived task, future dates, daily cap. Timer: start conflict, stop idempotency, refresh, midnight/DST split, pending note, finalize retry, rollback. Approvals: legal/illegal transitions, scope, self-approval, bulk atomicity, audit. Reports: cross-client staff deduplication, internal subtotal, all filters, date buckets, empty data, totals equality and drill-down. Package: clean install, config cache, no Filament, multiple panels, disabled features. Exports: correct filters, permissions, escaped text, bounds and file cleanup.
