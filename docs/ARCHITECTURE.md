# Architecture
One private Composer library with optional Filament integration in the same repository. Core must boot without Filament installed. Declare optional UI dependencies in Composer suggestions and install as development dependencies for integration tests; verify supported Filament discovery mechanism. Do not register Filament classes from core provider when absent. Host explicitly registers plugin. Avoid requiring Shield; permission adapter uses host Gate/policy integration, deny by default. Consuming Laravel applications integrate the package in place and own authentication, user management, branding and deployment. The workbench and isolated Laravel fixtures exist exclusively for package development and verification. Production settings come from the consuming application.

## Layout
```
src/TimesheetServiceProvider.php
src/Filament/TimesheetPlugin.php
src/Models/  src/Enums/  src/Contracts/
src/Actions/  src/Services/  src/Policies/  src/Events/
src/Exports/  src/Commands/
config/timesheet.php  database/migrations/  database/factories/
resources/views/  resources/js/  resources/css/  lang/en/
tests/Unit/  tests/Feature/  tests/Integration/  workbench/
```
Core: TimeEntryService, TimerService, ApprovalService, ReportService; use explicit actor arguments and transactions. Clock abstraction for deterministic tests, not an elaborate framework. UI calls services; never mutates protected state via generic resource forms. Domain events dispatched after commit. Exports use report DTO/query scope, not duplicated SQL. Avoid requiring queue workers for core use.

## Proposed public interfaces
- `TimerService::start(actor, taskId)`, `stop(actor)`, `finalize(actor, note)`, `discard(actor, reason)`
- `TimeEntryService::createManual(actor, data)`, `update(actor, entry, data)`, `delete(actor, entry)`
- `ApprovalService::submit/approve/return/reopen(actor, entryIds, reason)`; bulk operations atomic.
- `ReportService::summarize(actor, filters, grouping, period)`, `entries(actor, filters)`; normalized validated filters; same base query.
- Events TimerStarted, TimerStopped, TimeEntryCreated, TimeEntrySubmitted, TimeEntryApproved, TimeEntryReturned, TimeEntryReopened. IDs and minimal metadata; dispatch after commit.
- `timesheet:install` idempotently publishes config and documents migrate/plugin registration; never automatically runs destructive operations. No silent role elevation.

## Configuration
User model resolved from explicit config or host auth provider, user ID type fixed at install. Auth guard/panel scope, timezone, week start, feature toggles (timer/manual/approval/export/dashboard), permission mapping, export limits. Validate config; do not silently permit operations when feature disabled. Fixed table names. Register translations, views, migrations exactly once. Plugin registration scoped to designated panel; no duplicate routes/assets.

## Timer lifecycle
Dedicated session row per user with unique user key; transaction + unique constraint protects concurrent starts; duplicate key becomes domain conflict. Stop atomically stores server UTC end and moves to pending note; repeat stop returns existing stopped session. Finalize locks row, checks authorization, splits intervals by local dates, creates entries and removes session atomically; retry after successful finalize uses unique operation ID or returns already finalized result without duplicating entries. Discard requires reason and audit. Browser displays server start timestamp via Alpine/Livewire; refresh restores session; no periodic writes. Running sessions excluded from reports.

## Report pipeline
Authorize actor → validate filters → scope finalized entries → apply dates and dimensions → aggregate seconds and distinct user IDs → group and bucket → drill-down/export. Stable ordering and pagination. Use inclusive local work dates; group weeks by configured start and months by calendar month. XLSX/PDF export uses same filters, permission scope and totals at execution time; document concurrent changes may alter results between screen and export. No stored aggregate tables for v1.
