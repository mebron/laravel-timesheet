# Changelog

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
