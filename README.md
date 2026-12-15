# mebron/laravel-timesheet

Laravel package for consulting timesheets, with an optional Filament panel integration. Consuming applications own authentication, user management, branding and deployment. The workbench and isolated Laravel fixtures support package development and verification. A package installation serves one organization.

The development target is PHP 8.4 and Laravel 13. The optional panel uses Filament 5 and Livewire 4. See the [product requirements](docs/PRD.md) and [progress ledger](docs/PROGRESS.md) for scope and verification. The repository and distribution are private. Copyright © 2026 Mebron Technologies Pvt Ltd. Proprietary — All Rights Reserved.

## Install in a Laravel host

1. Configure the host's private Composer repository or a local path repository for development, then require `mebron/laravel-timesheet`. Composer discovery registers the core provider.
2. Run `php artisan timesheet:install`. It publishes `config/timesheet.php` and preserves existing configuration on subsequent runs.
3. Review the organization time zone and week start before recording time. Set `user_model` explicitly or configure the selected Laravel guard with an Eloquent user provider. The user model must use a single integer primary key on the same database connection as the package. Create the host user table before running the Timesheet migrations.
4. Configure authorization using the capabilities below, then run `php artisan migrate` in the host environment. If application configuration was cached, clear and rebuild it as part of the host's normal configuration deployment.

| Default ability | Grants |
|---|---|
| `timesheet.record` | Record and submit owned time. Recording requires membership in both the active project and task. |
| `timesheet.manage` | Manage master data and assignments. When combined with a review, report or reopen grant, grants organization-wide scope for that operation. |
| `timesheet.approve` | Review submitted time for assigned projects. Employees cannot approve their own time. |
| `timesheet.reopen` | Reopen approved entries within the actor's project scope, with an audit reason. |
| `timesheet.reports` | Read report and entry details within the actor's project scope. |
| `timesheet.export` | Download reports when the actor also has report access. |

Register each granted ability with Laravel's `Gate::define` and connect it to the host's role or permission checks. Undefined abilities deny access. A manager's scope comes from project assignments. Reports count all finalized statuses by default and include a status filter. Running and pending-note timers are excluded.

### Spatie Laravel Permission and Filament Shield

Set `'permission_driver' => 'spatie'` in the host's `config/timesheet.php` when its user model uses Spatie's `HasRoles` trait. Create the exact Timesheet permission names in the table for the user's Spatie permission guard. Assign the appropriate permissions to the user's role. Shield's generated Client, Project and Task permissions are separate from these capabilities. Grant `timesheet.manage` to administrators who should see and manage the master data, and `timesheet.record` to users who should see the employee Timesheet page.

To register the permission names from a host seeder, use the host's configured Spatie permission model. Replace `web` with the guard used for that role if it differs.

```php
$permission = config('permission.models.permission');

foreach (config('timesheet.permissions') as $ability) {
    $permission::findOrCreate($ability, 'web');
}
```

Spatie mode checks the user's permission grants directly. A Shield super-admin override implemented through Laravel Gate alone does not grant Timesheet access in this mode. The default `gate` driver supports existing host Gate integrations. After changing the driver, rebuild the host's config cache if applicable.

After running the package migrations, open **Time tracking → Timesheet settings** with the `timesheet.manage` capability to configure a **Staff role** and a **Client contact role**. The dropdowns use existing roles for the Timesheet guard. Leave a setting empty to allow any role. Existing assignments and contacts remain in place when a filter changes. New task assignments still require project membership.

Use **Client contact** on an external client company to link or clear an existing host user. The contact is a reference on the company record. It grants no Timesheet permissions.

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

### Client services

The optional Client Services module (recurring client work with cycles, stages, reminders, a client portal and deliverables) is controlled by two feature flags in `config/timesheet.php`: `timesheet.features.services` and `timesheet.features.client_portal`. Run `php artisan migrate` after upgrading. The in-app notifications use Laravel's `notifications` table, which is required: run `php artisan make:notifications-table` and migrate if the host does not have it yet.

**Capabilities.** Register these abilities with `Gate::define` like the others above. Undefined abilities deny access.

| Default ability | Capability | Grants |
|---|---|---|
| `timesheet.services.manage` | `services_manage` | Manage client services, templates, assignments, documents and imports. |
| `timesheet.services.work` | `services_work` | Work assigned services and move stages forward. |
| `timesheet.services.reports` | `services_reports` | Read service reports. |

**Contracts.** The host supplies its own client and document handling by implementing three contracts in `Mebron\Timesheet\Contracts\Services` and naming the classes in `config/timesheet.php` under `services.bindings`. A `null` value keeps the package default.

| Contract | Binding key | Default |
|---|---|---|
| `ClientDirectory` | `services.bindings.client_directory` | `NullClientDirectory` (no host clients) |
| `DocumentStore` | `services.bindings.document_store` | `LocalDocumentStore` (the `services.storage_disk` disk) |
| `DeliverablePublisher` | `services.bindings.deliverable_publisher` | `LocalDeliverablePublisher` |

`ClientDirectory::resolve($hostKey, $actor)` must find or create the package `Client` for the host key, store it in `host_key` and keep its portal contact in `timesheet_client_contacts`. It must be idempotent.

**Importing clients.** Once a `ClientDirectory` is bound, run `php artisan timesheet:services:import-clients --actor=<user id>`. The actor must hold `services_manage`. The command calls `resolve()` for every key from `all()` and prints how many clients were created and updated. It is safe to run again.

**Scheduling.** Schedule both commands daily at 06:00 in the organization time zone in the host's `routes/console.php`:

```php
Schedule::command('timesheet:services:daily')->dailyAt('06:00')->timezone(config('timesheet.timezone'));
Schedule::command('timesheet:services:remind')->dailyAt('06:00')->timezone(config('timesheet.timezone'));
```

`timesheet:services:daily` creates the next cycles and marks late stages as delayed. `timesheet:services:remind` sends the reminders and is safe to run more than once a day.

**Client portal.** With Livewire installed and `client_portal` enabled, the package registers the components `timesheet-services.my-services`, `timesheet-services.action-needed`, `timesheet-services.notifications-bell` and `timesheet-services.notifications-list`. Use them as `<livewire:timesheet-services.my-services />` in the host layout. To customize the markup, publish the views with `php artisan vendor:publish --tag=timesheet-portal-views`.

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
