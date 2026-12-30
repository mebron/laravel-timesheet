# Changelog

## v1.4.4 - 2026-12-30

- Added Unarchive for clients, projects, tasks and service templates. Projects of discontinued services stay archived.
- Added the optional `BatchDocumentStore` contract. Stores that implement it load documents for all clients at once on the service dashboard and expiry report; other stores keep working.
- Submitting, approving, returning and reopening time now write all selected entries together, so the number of queries no longer grows with the selection.
- The service pages ship their own styles, so their layout no longer depends on the CSS the host compiles. Run `php artisan filament:assets` after upgrading.

## v1.4.3 - 2026-12-30

- Fixed the review page: it shows employee names, leaves out the reviewer's own submitted time, and explains a refused selection instead of failing.
- Draft and returned timer entries can now be corrected or deleted. Timed activity can be shortened but not extended or moved to another day, and duration changes are audited.
- Moving a missed planned date ahead now clears the stage's delayed status. The earlier delay stays in its history.
- The staff workload report credits hours to the person who logged them.
- Document reminders are spaced per client, so a contact shared by several companies hears about each one.
- Retrying a reminder after a failed email no longer repeats the in-app notification.

## v1.4.0 - 2026-12-15

- Added the Client Services module: recurring client services with cycles, stages, templates, reminders, documents and deliverables, behind the `services` and `client_portal` feature flags.
- Added the `services_manage`, `services_work` and `services_reports` capabilities.
- Added the `ClientDirectory`, `DocumentStore` and `DeliverablePublisher` contracts, bound through `timesheet.services.bindings`.
- Added the optional Livewire client portal components and the `timesheet-portal-views` publish tag.
- Added the `timesheet:services:daily`, `timesheet:services:remind` and `timesheet:services:import-clients` commands.
- Upgrade: merge the new `services`, `features` and `permissions` config defaults, run `php artisan migrate`, make sure Laravel's `notifications` table exists, and schedule the daily commands.

## v1.3.0

- Added role filters for staff assignments and optional links from client companies to existing host contacts.
- Improved Timesheet forms with responsive layouts, clearer action labels, and inline validation.
- Run `php artisan migrate` in the host application after upgrading to create the role settings and client contacts tables.

## v1.2.0

- Added searchable staff selection with preloaded options for project and task assignments.

## v1.1.0

- Added opt-in Spatie permission checks for hosts using Laravel Permission or Filament Shield.
- Made the Filament weekly review test independent of the current date.

## v1.0.0

- Added the discoverable Laravel core, configuration installer, integer host identity and restrictive schema with an internal client.
- Added manual time, persistent timers with DST-aware daily segmentation, audited approvals, and project-scoped reporting.
- Added optional Filament master data, employee day/week views, review, and client, employee and project reports.
- Added private XLSX and PDF downloads with shared filters and exact report totals.
- Added package discovery, SQLite, MySQL, concurrency, Livewire and quality checks.
