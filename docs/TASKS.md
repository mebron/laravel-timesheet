# Implementation backlog

All tasks start pending. Dependencies are mandatory. Each task also satisfies AGENTS and QUALITY_GATE. Update PROGRESS rather than deleting tasks.

## T01 — Inspect repo and initialize package
- Status: pending
- Depends on: none
- Acceptance: Composer metadata, PSR-4, verified dependency constraints; no full Laravel app at root; preserve existing files.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T02 — Provider and configuration
- Status: pending
- Depends on: T01
- Acceptance: Core boots without Filament; config validation, migrations/views/lang registration and cache smoke test.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T03 — Testbench and quality tooling
- Status: pending
- Depends on: T02
- Acceptance: Pest, Pint, Larastan, workbench, documented runnable scripts and passing smoke tests.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T04 — CI foundation
- Status: pending
- Depends on: T03
- Acceptance: CI checks and real database service configured; phase gate recorded.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T05 — Master data migrations and models
- Status: pending
- Depends on: T04
- Acceptance: Clients/projects/tasks, fixed prefix, restrictive FKs, internal seed idempotent.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T06 — Host identity and assignments
- Status: pending
- Depends on: T05
- Acceptance: Configurable user resolver, key type validation, project/task pivots and membership tests.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T07 — Entries, sessions and audit schema
- Status: pending
- Depends on: T06
- Acceptance: Schema per DATABASE; unique session/user and operation segments; constraints tested.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T08 — Authorization and capability adapter
- Status: pending
- Depends on: T07
- Acceptance: Deny default; owner/manager/admin scopes and direct service tests.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T09 — Master data invariants
- Status: pending
- Depends on: T08
- Acceptance: Archive/reparent restrictions, scoped assignment updates, factories and phase gate.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T10 — Manual creation
- Status: pending
- Depends on: T09
- Acceptance: Validate note/date/duration/hierarchy; transaction and daily cap; multiple daily entries.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T11 — Manual editing/deletion
- Status: pending
- Depends on: T10
- Acceptance: Owner and editable status only; lock and recalculate caps; audit changes.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T12 — Timer start and restore
- Status: pending
- Depends on: T11
- Acceptance: Unique concurrent session, server clock, assignment checks, restoration.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T13 — Timer stop and pending note
- Status: pending
- Depends on: T12
- Acceptance: Idempotent stop, no report inclusion, recover on reload.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T14 — Finalize and discard
- Status: pending
- Depends on: T13
- Acceptance: Atomic split by local midnight, DST, retry safety, audit discard and manager recovery.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T15 — Domain summaries and concurrency tests
- Status: pending
- Depends on: T14
- Acceptance: Daily/weekly totals; real engine multi-connection tests; phase gate.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T16 — Filament plugin registration
- Status: pending
- Depends on: T15
- Acceptance: Optional plugin, scoped panel navigation, translations, absence of Filament safe.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T17 — Master data resources
- Status: pending
- Depends on: T16
- Acceptance: Client/project/task CRUD and assignments through authorized actions; archive only.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T18 — Employee manual interface
- Status: pending
- Depends on: T17
- Acceptance: Dependent selects, manual modal, validation errors and authorized edits.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T19 — Employee live timer interface
- Status: pending
- Depends on: T18
- Acceptance: Persistent elapsed display, stop/note/discard, refresh and no periodic writes.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T20 — Daily/weekly grid
- Status: pending
- Depends on: T19
- Acceptance: Task rows, dates, totals, drill-down, mobile list; phase gate.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T21 — Approval service
- Status: pending
- Depends on: T20
- Acceptance: Submit/approve/return/reopen transitions, scope, self-approval denied, reason and audit.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T22 — Approval interface
- Status: pending
- Depends on: T21
- Acceptance: Bulk actions atomic, review filters and locked entry UI.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T23 — Shared report query and grouping
- Status: pending
- Depends on: T22
- Acceptance: Client/employee/project totals reconcile; distinct staff, internal subtotal, periods and filters.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T24 — Report UI and dashboard
- Status: pending
- Depends on: T23
- Acceptance: Three grouping views, drill-down to original entries, shared totals, scope tests.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T25 — XLSX export
- Status: pending
- Depends on: T24
- Acceptance: Real Excel format, same filters/totals, formula safety, private delivery and bounds.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T26 — PDF export
- Status: pending
- Depends on: T25
- Acceptance: Readable paginated report, same filters/totals, safe rendering; phase gate.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T27 — Install and configuration documentation
- Status: pending
- Depends on: T26
- Acceptance: Idempotent install command, clean host with and without plugin, upgrade instructions.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T28 — Security hardening
- Status: pending
- Depends on: T27
- Acceptance: All SECURITY scenarios covered; dependency audit; no secrets or unauthorized exports.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T29 — Performance and UX review
- Status: pending
- Depends on: T28
- Acceptance: Bounded queries/exports, indexes, representative synthetic dataset, responsive and accessible UI.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T30 — Release candidate
- Status: pending
- Depends on: T29
- Acceptance: Full technical release gates, changelog, verified compatibility, and a private v1.0.0 release checklist. Owner approval of release, license and reuse rights is required before tagging or publishing.
- Evidence: tests, diff and recorded commands; no unresolved security failures.

## T31 — Standalone integration
- Status: cancelled due to the finalized package-only scope.
- The workbench and isolated Laravel fixtures remain for package testing and integration verification.
