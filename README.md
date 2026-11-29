# mebron/laravel-timesheet

Laravel package for consulting timesheets, with an optional Filament panel integration. Consuming applications own authentication, user management, branding and deployment. The workbench and isolated Laravel fixtures support package development and verification. A package installation serves one organization.

The development target is PHP 8.4 and Laravel 13. The optional panel uses Filament 5 and Livewire 4. See the [product requirements](docs/PRD.md) and [progress ledger](docs/PROGRESS.md) for scope and verification. The repository and distribution are private. The target is v1.0.0. Copyright © 2026 Mebron Technologies Pvt Ltd. The intended license is Proprietary — All Rights Reserved. Release and contractual reuse rights require owner approval before publication.

## Install in a Laravel host

1. Configure the host's private Composer repository or a local path repository for development, then require `mebron/laravel-timesheet`. Composer discovery registers the core provider.
2. Run `php artisan timesheet:install`. It publishes `config/timesheet.php` and preserves existing configuration on subsequent runs.
3. Review the organization time zone and week start before recording time. Set `user_model` explicitly or configure the selected Laravel guard with an Eloquent user provider. The user model must use a single integer primary key on the same database connection as the package. Create the host user table before running the Timesheet migrations.
4. Configure the host Gate abilities below, then run `php artisan migrate` in the host environment. If application configuration was cached, clear and rebuild it as part of the host's normal configuration deployment.

| Default ability | Grants |
|---|---|
| `timesheet.record` | Record and submit owned time. Recording requires membership in both the active project and task. |
| `timesheet.manage` | Manage master data and assignments. When combined with a review, report or reopen grant, grants organization-wide scope for that operation. |
| `timesheet.approve` | Review submitted time for assigned projects. Employees cannot approve their own time. |
| `timesheet.reopen` | Reopen approved entries within the actor's project scope, with an audit reason. |
| `timesheet.reports` | Read report and entry details within the actor's project scope. |
| `timesheet.export` | Download reports when the actor also has report access. |

Register each granted ability with Laravel's `Gate::define` and connect it to the host's role or permission checks. Undefined abilities deny access. A manager's scope comes from project assignments. Reports count all finalized statuses by default and include a status filter. Running and pending-note timers are excluded.

Use a shared Laravel cache store with atomic increments when deploying multiple application processes. The `write_limits` settings control the package's per-user write rate limit.

### Filament panel

Install Filament 5 and Livewire 4 in the host and configure the panel's authentication middleware. Inside the selected panel provider, add:

```php
->plugin(new \Mebron\Timesheet\Filament\TimesheetPlugin)
```

Set `panel_id` to that panel ID when the host uses multiple panels. Set `guard` if the panel uses a guard other than the default Laravel guard. The panel and Timesheet guards must match, and the panel must serve a single organization. Run `php artisan filament:assets` to publish panel assets, including the responsive timesheet styles.

### Configuration and customization

Use `config/timesheet.php` to set the organization timezone, ISO weekday for the start of the week, host user model, panel and guard, Gate ability names, feature toggles, and export and write limits. Configure branding and authentication in the consuming Filament panel. Override translated labels in the host's `lang/vendor/timesheet` directory.

Excel and PDF downloads use the currently applied filters and are streamed to the requesting user. The service rechecks report and export permissions and project scope before delivery. Bound the date range and row counts in `export_limits`. The PDF has a separate row cap for rendering. Report and export totals can reflect changes made between requests.

### Upgrades

Read the changelog, verify the new dependency constraints in a disposable host, and back up the host database according to its normal procedures. Update the package through Composer, merge new configuration defaults, review the migration plan and run the forward migrations. Republish Filament assets if using the panel. Test the upgrade from the previously installed version before deploying it. Preserve package history when changing the host user model, key type, or organization time zone.

## Develop and test

With PHP 8.4, Composer 2, and the SQLite, Intl and Zip PHP extensions enabled:

```sh
composer install
composer check
composer workbench -- about
```

Run Pest with `composer test`, the Pint check with `composer lint`, and Larastan with `composer analyse`. Pass filters through Composer, for example `composer test -- --filter=ManualEntryTest`.

The isolated Laravel fixture exercises package discovery, installation, migrations, manual recording and daily totals with core dependencies only. Its first invocation writes the configuration cache and its second verifies the cached boot and clears it. The Filament integration suite uses Testbench to exercise registration and panel actions.

```sh
composer --working-dir=tests/Fixtures/core-host install
php tests/Fixtures/core-host/smoke.php
php tests/Fixtures/core-host/smoke.php
```

Tests use in-memory SQLite by default. For the real database group, enable PDO MySQL and set `TIMESHEET_TEST_DB=mysql`, `DB_HOST=127.0.0.1`, the disposable instance's `DB_PORT`, `DB_DATABASE=timesheet_test`, and the test credentials in `DB_USERNAME` and `DB_PASSWORD`. Run `composer test -- --group=database`. The group runs schema operations and uses independent processes for MySQL concurrency tests. CI provisions a disposable MySQL 8.4 service.
