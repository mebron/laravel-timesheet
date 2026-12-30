# Progress ledger

Initial state: no implementation verified. Repository reported created by owner; remote access not verified.

| Task | Status | Commit | Evidence / blocker |
|---|---|---|---|
| T01 | complete | — | Composer metadata, autoloading and locked dependency resolution verified. |
| T02 | complete | — | Resource registration, invalid configuration and isolated cached boot verified. |
| T03 | complete | — | Pest, Pint, Larastan and Testbench Workbench checks passed. |
| T04 | complete | — | PHP 8.4 quality workflow and MySQL 8.4 service configured. Local phase gate passed. |
| T05 | complete | — | Master-data migration, models and restrictive constraints verified on SQLite and MySQL. |
| T06 | complete | — | Host identity and assignment pivots verified with signed INT and unsigned BIGINT keys. |
| T07 | complete | — | Entry, timer and audit schema and constraints verified on SQLite and MySQL. |
| T08 | complete | — | Explicit capability and scope tests passed. |
| T09 | complete | — | Audited master-data changes, factories and Phase 2 quality gate passed. |
| T10 | complete | — | Manual creation, bounds and DST-aware daily limits verified. |
| T11 | complete | — | Owned manual edits and deletion with locked statuses and auditing verified. |
| T12 | complete | — | Persistent timer start and restoration verified. |
| T13 | complete | — | Idempotent stop and pending-note state verified. |
| T14 | complete | — | Atomic DST split, retry, discard and manager recovery verified. |
| T15 | complete | — | Summary and independent-process MySQL concurrency verified. Phase 3 gate passed. |
| T16 | complete | — | Panel-scoped registration, guard check, translation and core-only boot verified. |
| T17 | complete | — | Audited Filament master-data actions and scoped assignments verified. |
| T18 | complete | — | Dependent manual form, validation and forged-entry denial verified. |
| T19 | complete | — | Persisted timer restoration, stop and note finalization verified through Livewire. |
| T20 | complete | — | Day/week summary, mobile markup and scoped cell drill-down verified. |
| T21 | complete | — | Atomic approval transitions, audit history and scoped reviewers verified. |
| T22 | complete | — | Owner weekly submission and manager-review bulk action verified in Filament. |
| T23 | complete | — | Scoped totals, dimensions, distinct staff and drill-down reconciliation verified. |
| T24 | complete | — | Report views, filters, summary and scoped drill-down verified in Filament. |
| T25 | complete | — | Real XLSX, typed text, scopes, totals and cleanup verified. |
| T26 | complete | — | Paginated PDF, safe rendering, scopes, totals and limits verified. |
| T27 | complete | — | Config-only installer, clean core boot, config cache and schema smoke verified. |
| T28 | complete | — | Write limits, guarded panel scope, export rechecks and no-advisory audit verified. |
| T29 | complete | — | Synthetic performance gate, desktop and mobile browser review, and PDF rendering checks passed. |
| T30 | technical work complete, awaiting owner | — | Private v1.0.0 candidate. Owner approval checklist below. |
| T31 | cancelled | — | Finalized scope is the reusable Laravel package and its integrated Filament plugin. |

## Session log
Append date, task, files changed, commands/results, decisions, outstanding blockers and next task. Never overwrite earlier evidence.

### 2026-11-29 — Phase 1, T01–T04

- **T01**. Added the package manifest, development lockfile and PSR-4 mappings. `php -v` and `composer --version` reported PHP 8.4.15 and Composer 2.9.5 (exit 0). The initial sandboxed Composer update failed with curl error 7 (exit 1). `composer update --no-interaction --prefer-dist --no-progress` with approved network access resolved and installed 171 dependencies (exit 0, no advisory reported). Verified Laravel 13.44.1, Filament 5.12.1, Livewire 4.4.10, Testbench 11.3.0 and Workbench 11.3.0 against installed manifests and source. Filament's installed `Panel::plugin()` API supports explicit host registration, scheduled for T16.
- **T02**. Added the discoverable provider, publishable configuration and resource paths. `composer test -- --filter=configuration` passed (exit 0, 9 tests, 22 assertions). `composer --working-dir=tests/Fixtures/core-host update --no-interaction --prefer-dist --no-progress` installed the separate dependency graph (exit 0). Running `php tests/Fixtures/core-host/smoke.php` twice succeeded (exit 0 each), including uncached discovery, nested configuration defaults, writing the config cache and booting from that cache while Filament and Livewire were absent.
- **T03**. Added Pest, Pint, Larastan, the architecture test, Workbench configuration and documented Composer scripts. `composer workbench -- about` booted the development host (exit 0). The initial aggregate check exposed a disk-backed SQLite default, dependency tests picked up under the isolated fixture, and a Larastan provider type error. The final gate used in-memory SQLite, excluded the fixture from suite discovery and injected the config repository contract.
- **T04 and phase gate**. Added the GitHub Actions quality and MySQL 8.4 jobs. `php vendor/bin/yaml-lint .github/workflows/quality.yml testbench.yaml` passed (exit 0, 2 YAML files). `composer check` passed (exit 0) with strict Composer validation, 11 Pest tests and 28 assertions including the architecture check, full Pint, and Larastan level 8. `composer test -- --group=database` also passed against a separately initialized loopback MySQL 8.4.7 server (exit 0, 1 test and 2 assertions). Phase 1 registers the package migration path and exercises database connectivity. Schema migration and constraint tests begin in T05.
- **Decisions and next task**. The PHP constraint is confined to 8.4, the sole CI target. The Composer proprietary classification reflects D12 and leaves contractual license text for owner confirmation. The workflow was validated locally and has no hosted run yet. No local commit was created. Next task is T05, master data migrations and models.


### 2026-11-29 — Phase 2, T05–T07

- **T05**. Added the master-data migration, client/project/task Eloquent models, the protected internal client and integration tests. Updated the lockfile with `COMPOSER_DISABLE_NETWORK=1 composer update --no-interaction --prefer-dist --no-progress --no-audit` (exit 0, resolved versions unchanged). `composer test -- --group=database` passed on SQLite and on a disposable MySQL 8.4.7 instance (exit 0 each, 2 tests and 18 assertions). `composer analyse` passed (exit 0). Pint formatted the changed PHP files (exit 0).
- **T06**. Added the Eloquent host identity resolver and distinct membership pivots. Migrations inspect the host table's primary key and match integer width and signedness on the package connection. `composer test -- --filter=AssignmentsTest` passed (exit 0, 4 tests and 23 assertions). The MySQL 8.4.7 database group passed (exit 0, 5 tests and 38 assertions). Larastan flagged invariant relationship generic types initially and passed after the annotations were corrected to match the model/Authenticatable intersection.
- **T07**. Added time entries, timer sessions and append-only audit records with UTC instant casts and constraint tests. `composer test -- --group=database` passed on SQLite and disposable MySQL 8.4.7 (exit 0 each, 6 tests and 49 assertions). `composer analyse` passed (exit 0), and Pint formatted the new PHP files (exit 0).


- **T08**. Added and registered the entry policy and implemented the host Gate adapter. Every capability uses a defined host ability. Project membership scopes management review unless the actor also has the explicit global management grant. `composer test -- --filter=AuthorizationTest` passed (exit 0, 1 test and 17 assertions). `composer test -- --filter=ProviderTest` passed (exit 0, 9 tests and 22 assertions). Pint and Larastan passed.
- **T09 and Phase 2 gate**. Added master-data operations with transactional archives, history and open-session checks, scoped membership changes, audit writes and reusable factories. Project revocation also removes dependent task memberships. A task with existing members can move only when the destination project already includes those members. `composer check` passed after correcting archive row lookup typing (exit 0, 19 tests and 109 assertions, strict Composer validation, architecture test, full Pint and Larastan). `composer test -- --group=database` passed against disposable MySQL 8.4.7 (exit 0, 7 tests and 63 assertions). Running `php tests/Fixtures/core-host/smoke.php` twice passed (exit 0 each). Next task is T10.


### 2026-11-29 — Phase 3, T10–T15

- **T10–T11**. Added server-clock and local calendar handling, transactional manual entry writes, cap validation, audit records and commit-time creation events. The first cap test caught an SQLite date equality issue caused by the Eloquent date cast storing a timestamp. Store canonical date strings for both engines. `composer test -- --filter=ManualEntryTest` passed (exit 0, 2 tests and 29 assertions). Pint and Larastan passed.
- **T12–T14**. Added persistent start and restore, idempotent stop, interval overlap validation, atomic local-day segmentation, and audited owner discard and scoped manager recovery. Finalize and discard require the operation UUID so stale requests cannot resolve a replacement session. Stop also accepts the UUID for stale-client protection. `composer test -- --filter=TimerTest` passed (exit 0, 4 tests and 34 assertions). Pint and Larastan passed.
- **T15 and Phase 3 gate**. Added owner daily and weekly summary aggregation. `composer check` passed (exit 0, 26 tests and 180 assertions, strict Composer validation, architecture test, full Pint and Larastan). The SQLite pass deferred the MySQL-only concurrency case. The first MySQL database run passed all 14 non-concurrency tests (134 assertions) and exposed missing provider registration in the independent worker bootstrap. Fixed registration, then `composer test -- --group=concurrency` passed on disposable MySQL 8.4.7 (exit 0, 1 test and 17 assertions), using separate PHP processes and database connections for both start and finalize. Next task is T16.


### 2026-11-29 — Phase 4, T16–T20

- Explicit plugin registration scopes pages and resources to the selected Filament panel. The installed Filament 5.12.1 and Livewire 4.4.10 APIs were verified through the development host. Dedicated Filament tests enable package discovery while core tests boot with only the package provider.
- `composer test -- --filter=PluginTest` passed (exit 0, 2 tests and 6 assertions). `composer test -- --filter=MasterResourcesTest` passed (exit 0, 1 test and 17 assertions). `composer test -- --filter=TimesheetLivewireTest` passed (exit 0, 2 tests and 43 assertions) covering validated forms, forged foreign entry IDs, escaped notes, mobile markup, nested drill-down and timer restoration. The full SQLite run after T20 passed 31 tests and 246 assertions, with the concurrency test reserved for MySQL. The first Laravel static check found timer closure annotations and a Carbon locale return type issue. The subsequent full gate listed below passed.

### 2026-11-29 — Phase 5, T21–T26

- `composer test -- --filter=ApprovalTest` passed (exit 0, 1 test and 16 assertions) for scope, self-approval, batch atomicity and audit history. `composer test -- --filter=ReviewPageTest` passed (exit 0, 1 test and 14 assertions).
- `composer test -- --filter=ReportTest` passed (exit 0, 1 test and 27 assertions). `composer test -- --filter=ReportsPageTest` passed (exit 0, 1 test and 9 assertions). Reports and exports share normalized filters and the same finalized-entry query scope.
- OpenSpout 4.33.0 and Dompdf 3.1.6 were verified from installed code. OpenSpout became a runtime dependency without a resolved-version change. `composer update dompdf/dompdf --with-dependencies --no-interaction --prefer-dist --no-progress` installed Dompdf and dependencies (exit 0, no advisories reported). XLSX text cells are typed strings and duration is exported as numeric seconds. PDF rendering disables remote access, PHP, and JavaScript. Temporary downloads recheck the actor's scope before transmission and are removed even when delivery is denied. The PDF row cap defaults to 1,000 and is configurable below the overall export cap. The final suite verifies both formats, including formula-like text, markup escaping, pagination, exact scoped totals and cleanup.

### 2026-11-29 — Phase 6, T27–T30

- `timesheet:install` publishes configuration and preserves host edits. The isolated Composer core fixture booted with Filament and Livewire physically absent and ran installation twice, schema migrations twice, a fresh cached boot and cache cleanup (both `php tests/Fixtures/core-host/smoke.php` invocations exited 0).
- The package enforces feature toggles, permission checks, integer actor identity on the package connection, panel guard/scope and a configurable per-actor write rate limit. The package Filament plugin requires a single-organization panel. `composer audit --locked --no-interaction` exited 0 with no security vulnerability advisories. A source-tree scan found no private key or common access-token patterns. Test fixtures and exports used synthetic data.
- `composer check` passed (exit 0, 40 tests and 354 assertions, strict Composer validation, architecture test, full Pint and Larastan level 8). The MySQL-only test deferred in the SQLite run passed in the disposable real-engine run. `composer test -- --group=database` passed on MySQL 8.4.7 (exit 0, 19 tests and 220 assertions), including independent worker processes, schema constraints, approval atomicity, report totals and private exports. The complete Phase 3 MySQL rerun also passed (exit 0, 15 tests and 151 assertions). `php vendor/bin/yaml-lint .github/workflows/quality.yml testbench.yaml` passed (exit 0). PHP 8.4 / Laravel 13 are the only runtime versions verified. MySQL 8.4 is the verified production engine.
- `composer test -- --filter=ReportPerformanceTest` passed (exit 0, 1 test and 8 assertions) with 3,600 synthetic entries and 60 staff. It asserts one SQL query to aggregate the scoped project report and at most six queries for a paginated detail response. The day/week page reuses today's and the current week's summaries on its initial render.
- Release decisions awaiting owner confirmation include D12 license and reuse rights, integer key/model selection for the first host, organization timezone and week start, midnight and overlap handling, approval/self-approval rules, and accounting status defaults (D04–D06, D09–D10, D13). No local tags or existing Git history are available for an upgrade-from-tag test. The GitHub Actions workflow has no hosted run in this checkout. T31 requires authorization for a separate host path. No package publication, production changes or commits were made.


- **Browser and PDF review**. Published Filament assets into an isolated synthetic Laravel host using `filament:assets` (exit 0). A localhost Playwright run in Chromium verified desktop (1440 px) and mobile (390 px) layouts, keyboard focus, scoped cell drill-down and live XLSX/PDF downloads (exit 0). The first browser attempts exposed sandbox launch restrictions and incomplete HTTP bootstrap in the disposable fixture, both corrected before the final run. The mobile list includes the selected period total. `pdfinfo` identified a six-page A4 PDF with JavaScript absent. `pdftoppm -r 95 -png` rendered the sample, and visual inspection led to keeping short entry headings and notes together. Inspected the corrected pagination. The last conditional release item is owner confirmation for T30, followed by a separately authorized T31.

### 2026-11-29 — Hosted release checks

- [Initial GitHub Actions run](https://github.com/mebron/laravel-timesheet/actions/runs/46259500718) passed MySQL. Six Filament tests failed in the quality job because the clean Testbench checkout did not load the Filament providers.
- Commit `3e0e46f` explicitly registers the installed Filament, Livewire, and Blade UI providers in the Filament test harness. `composer test -- tests/Filament` passed (exit 0, 7 tests and 89 assertions) and `composer lint` passed (exit 0).
- [Hosted rerun](https://github.com/mebron/laravel-timesheet/actions/runs/46259658589) passed both quality and MySQL, including Workbench and the isolated core-host smoke. GitHub reported a nonblocking Node.js 20 deprecation warning for the checkout action. T30 awaits owner confirmation.

### 2026-11-29 — Final package scope and v1.0.0 approval checklist

T31 is cancelled. The package and its optional built-in Filament plugin are the deliverable. The workbench and isolated consumers are verification fixtures. Production consumers configure their own identity, branding and deployment. The copyright notice specifies Mebron Technologies Pvt Ltd and Proprietary — All Rights Reserved.

- [x] Confirm the GitHub repository is private. `gh repo view mebron/laravel-timesheet --json nameWithOwner,isPrivate,viewerPermission,defaultBranchRef` returned `isPrivate=true`.
- [x] Verify the Composer-installed core with Filament and Livewire absent. The isolated fixture resolved its dependencies and passed installation, migration, manual recording, the 900-second daily total, and cached boot. Both `php tests/Fixtures/core-host/smoke.php` invocations exited 0.
- [x] Verify plugin registration and functionality, package checks and real MySQL concurrency. The [hosted quality gates](https://github.com/mebron/laravel-timesheet/actions/workflows/quality.yml) cover the Filament integration suite, Workbench and the core-host fixture. Earlier browser verification covered desktop, mobile, drill-down and both exports.
- [x] Review dependencies and upgrade guidance. `composer audit --locked --no-interaction` exited 0 with no vulnerability advisories. No previous release tag exists in this checkout for an upgrade-from-tag test.
- [ ] Owner approves the copyright notice and proprietary terms, and confirms contractual rights to reuse and distribute the package privately.
- [ ] Owner confirms any first-consumer deployment settings, including identity and guard, time zone and week start, approval rules, and report status defaults. The package uses configurable defaults.
- [ ] Owner approves tagging and publishing v1.0.0 through the authorized private distribution channel.

### 2026-11-30 — Spatie and Shield authorization

- Added opt-in `timesheet.permission_driver=spatie` using the host model's permission check. Existing installations default to the explicit Gate driver, including hosts with a pre-update config cache. The package retains the current capability names, scopes and Filament independence.
- `composer test -- --filter=AuthorizationTest` passed (2 tests, 22 assertions). Full `composer test` passed (42 tests, 361 assertions; the MySQL-only concurrency test was deferred). Fixed the Filament review fixture clock so the weekly test remains deterministic across calendar weeks. `composer lint` and `php vendor/bin/phpstan analyse --no-progress --debug` passed. Used serial static analysis after a parallel Windows Testbench cache-file rename failed. Both isolated core smoke invocations passed without Filament or Livewire.

### 2026-11-30 — Filament staff assignment picker

- Replaced manual ID tags with a searchable multi-select that preloads up to 50 candidates. Projects list existing host users and tasks list members of their parent project. Existing selections resolve by ID, and assignment writes continue through the audited service.
- `composer test -- --filter=MasterResourcesTest` passed (2 tests, 40 assertions). Full `composer test` passed (43 tests, 384 assertions; MySQL-only concurrency deferred). `composer lint` and `php vendor/bin/phpstan analyse --no-progress --debug` passed.

### 2026-11-30 — Filament form refinement

- Refined master-data forms, assignments, manual entries, timer dialogs, approval actions and report filters. Used responsive Filament grids, bounded searchable options, translated action labels and scoped validation. Duplicate codes appear on the code field. Report filters validate date order and can reset to defaults.
- Full `composer test` passed (43 tests, 397 assertions; MySQL-only concurrency deferred). The final Filament rerun via `composer test -- tests/Filament` passed (8 tests, 125 assertions), and `composer lint` passed. Serial `php vendor/bin/phpstan analyse --no-progress --debug` passed. The synthetic localhost Chromium fixture verified manual entry, staff assignment and report filters at 1440 px and 390 px. Reviewed rendered screenshots at both widths.

### 2026-11-30 — Staff and client contact role settings

- Added guard-scoped role filters and optional external client contacts. The settings page requires `timesheet.manage`. Existing selections survive filter changes, new assignments are checked server-side, and client contacts confer no permissions.
- `composer test` passed (44 tests, 421 assertions, one MySQL-only test deferred). `composer test -- --group=database` passed on disposable MySQL 8.4.7 (20 tests, 244 assertions), including the deferred concurrency test. Strict Composer validation, Pint, serial Larastan and workflow YAML validation passed. Both `php tests/Fixtures/core-host/smoke.php` invocations passed without Filament or Livewire.

### 2026-12-15 — Client Services module (v1.4.0)

- Added the `timesheet:services:import-clients --actor=<id>` command (requires `services_manage`; idempotent; reports created and updated counts), the README "Client services" section and the v1.4.0 changelog entry. v1.4.0 is not tagged or merged yet; that awaits owner approval.
- Verification: see the task 19 report; `composer check` passed.

### 2026-12-30 - Review, timer correction, stage, report and reminder fixes

- Fixed seven defects found in a module review; see the v1.4.3 changelog entry. Each has a regression test that failed first. D09 (returned entries editable) now also holds for timer entries.
- Full Pest suite passed (269 tests; MySQL-only concurrency deferred to CI). Pint and serial PHPStan passed.

### 2026-12-30 - Unarchive, batched queries and service page styles

- Added unarchive for master data and service templates, one-pass writes for approval transitions, the optional `BatchDocumentStore` contract and package-owned styles for the service pages; see the v1.4.4 changelog entry.
- On SQLite with 80 clients the service dashboard went from 86 to 7 queries and the document expiry report from 81 to 2. Approving 100 entries went from 206 to 8 queries.
- Full Pest suite passed (274 tests; MySQL-only concurrency deferred to CI). Pint and serial PHPStan passed. Archive, unarchive and the restyled pages were checked in a browser with synthetic data.
