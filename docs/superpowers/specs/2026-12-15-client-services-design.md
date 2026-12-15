# Client Services, Onboarding & Work Tracking — Design

Date: 2026-12-15 · Package: `mebron/laravel-timesheet` · Source: *FRD – Client Service Onboarding & Work Tracking* (Finhive portal, 8 Dec 2026)

## 1. Intent

Add a **Services** module to the timesheet package. Admin attaches services (VAT return, bookkeeping, audit…) to a client with key dates, fields, required documents and assigned staff. Staff move each work cycle through dated stages. The system reminds staff, admin and clients. Clients see their own services and progress, read-only, in the host's existing client portal. The first host is Finhive; the package must stay reusable by any Laravel host.

Success = every FRD requirement (sections 2–9) is met in Finhive, with Finhive supplying only adapters, permissions and portal placement.

## 2. Goals, non-goals, anti-goals

**Goals**
- Configurable service templates (custom fields, due-date rules, document checklist, default stages, reminder timings) plus one-off custom services.
- Work cycles with stages that have planned/actual dates and the FRD delay rule; recurring services generate a new cycle per period.
- Staff "My Work", progress notes, filing references, deliverables, closure request → admin approval.
- Ten reminder triggers (FRD §7) via in-app (database) and mail notifications; staff snooze ≤ 2 days.
- Client portal components: My Services, Action needed, Notifications.
- Admin dashboard report + six exportable reports (Excel/PDF).
- Key rules of FRD §9 enforced in services, not just UI.
- Every service is automatically linked to a timesheet Project so staff can log hours against it.

**Non-goals**
- Clients uploading documents, changing dates or approving drafts inside the portal (FRD: portal is read-only). "Client approval" is a stage staff record.
- Building the actual services catalogue content (admin creates them).
- Multi-contact clients (one portal contact per client stays, matching Finhive's one-user-per-company model).
- SMS/WhatsApp channels.

**Anti-goals**
- Package code that references Finhive classes (`App\Models\Document`, `FileUpload`, Flux components). All host coupling goes through contracts.
- Duplicate file storage: a delivered file must exist once and appear in both the service and the host's Files section.
- Staff or clients mutating protected state through generic Filament resource forms (existing package rule: UI calls services).
- Requiring a queue worker for core correctness.

## 3. Constraints (from the existing package)

- PHP 8.4, Laravel 13, Filament 5 / Livewire 4 optional. Core must boot without Filament **or Livewire**; portal components register only when Livewire is installed.
- Fixed `timesheet_` table prefix; host user FK via `HostUser::addForeignKey`; UTC timestamps; organization timezone from config for date math.
- Domain logic in `final readonly` services taking an explicit `$actor`, wrapped in `DB::transaction`, rate-limited by `WriteRateLimiter`, audited via `AuditLog`, events dispatched after commit.
- Authorization through `TimesheetAccess::allows()` with configurable ability names (gate or spatie driver). Deny by default.
- Exports reuse openspout (XLSX) and dompdf (PDF) the way `ReportDownload` does.
- The PRD currently lists "customer portal" and "client login" as excluded. This work reverses that; record as **D16** in `docs/DECISIONS.md` and update PRD scope.

## 4. Approaches considered

| | Approach | Trade-off | |
|---|---|---|---|
| A | Package owns the domain, defines **contracts** for document storage, deliverable publishing and portal notification; host plugs in adapters. Package ships optional Livewire portal components with publishable views. | More surface area (contracts + default implementations), but files stored once and the package stays reusable. | **Chosen by user** |
| B | Package owns everything including its own document/file tables and portal pages. | Simpler, but duplicates Finhive's Document Tracker and Files Uploaded — violates "stored once, shown in both". | Rejected |
| C | Package does admin/staff only; host builds portal and documents. | Splits one feature across repos; contradicts "build it inside the package". | Rejected |

**Timesheet linkage** — user chose **automatic, one Project per service** (over manual linking or no linking).

## 5. Domain model

All tables prefixed `timesheet_`. `user` = host user FK. Timestamps UTC.

### 5.1 Catalogue
- **service_templates**: `id, name, code (unique), description, frequency (enum: one_off, monthly, quarterly, half_yearly, yearly), is_custom bool` (custom = created for a single client, hidden from catalogue), `reminder_settings json` (overrides of default §8 timings), `archived_at`.
- **service_template_fields**: `id, template_id, key, label, type (text, number, date, select, boolean), options json (select), required bool, position`.
- **service_template_stages**: `id, template_id, name, position, offset_days int nullable` (planned date = cycle due date + offset; negative = before; null = no planned date), `is_filing bool` (marks the "Filed / submitted" stage used by the closure rule), `awaits_client enum nullable (information, approval)` (drives client reminders and "Action needed").
- **service_template_documents**: `id, template_id, document_type (string key from host's DocumentStore::types()), label, required bool`.
- **Due-date rule** stored on template: `due_rule json nullable` → `{anchor: period_end|fy_end|start_date, offset: int, unit: days|months}`. Examples: VAT `{period_end, 28, days}`; corporate tax `{fy_end, 9, months}`.

### 5.2 Client services
- **client_services**: `id, client_id → timesheet_clients, template_id nullable, project_id → timesheet_projects (unique), name, start_date, end_date nullable, frequency, assigned_user_id (required), reviewer_user_id nullable, referral_partner (string nullable — free text; host may resolve partner names via contract later), remarks text, field_values json, due_rule json (copied from template, editable), status enum (active, discontinued, completed), discontinued_reason, discontinued_at`.
- **service_cycles** (work cycles): `id, client_service_id, period_start, period_end, period_label ("Q3 2026"), due_date, original_due_date, status enum (open, closure_requested, closed), closure_requested_by/at, closed_by/at`. Unique `(client_service_id, period_start)`.
- **cycle_stages**: `id, cycle_id, name, position, is_filing, awaits_client, planned_date nullable, original_planned_date nullable, actual_date nullable, status enum (pending, in_progress, done, delayed), delay_reason enum nullable (client_delay, missing_documents, workload, system_issue, other), delay_explanation text nullable, last_reminded_at`.
- **stage_date_changes** (history, kept for delay report): `id, stage_id, field (planned_date|actual_date|due_date), old_value, new_value, reason, delay_reason, actor_id, created_at`. Delay history = rows here plus current stage state; never deleted.
- **cycle_notes**: `id, cycle_id, author_id, body, filing_reference nullable, share_with_client bool, created_at`.
- **cycle_deliverables**: `id, cycle_id, kind enum (working_file, draft, deliverable), label, host_reference string` (id returned by the host `DeliverablePublisher`), `uploaded_by, created_at`. Working files are internal. Drafts are visible to the client (for "Client approval") but do not count for closure and never trigger `client_filed`; publishing a draft starts the `client_approval_pending` reminder. Deliverables are the final filed output, published to the client.
- **document_requests**: `id, cycle_id, document_type, label, status enum (requested, received, waived), requested_at, received_at, host_document_reference nullable, last_reminded_at`. Created from template checklist minus documents already valid on file.
- **reminder_snoozes**: `id, user_id, notifiable_key (string: reminder type + subject id), snoozed_until`. Only for snoozable types.
- **reminder_log**: `id, reminder_type, subject_type, subject_id, recipient_id, sent_on date`. Unique `(reminder_type, subject_type, subject_id, recipient_id, sent_on)` — makes the scheduler idempotent.

Notifications themselves use Laravel's `notifications` table (database channel) on the host user, which gives read/unread for the bell for free. Host must have the notifications table (Finhive does).

## 6. Host contracts (Approach A)

In `src/Contracts/Services/`. Bound in the core provider to safe defaults; host rebinds.

```php
interface ClientDirectory {
    /** Host clients Admin can pick when adding a service: [hostKey => display name] (searchable) */
    public function search(string $term, int $limit = 50): array;
    /** Resolve or create the package Client for a host client and set its portal contact. Idempotent. */
    public function resolve(string|int $hostKey, Authenticatable $actor): Client;
}
interface DocumentStore {
    /** @return array<string,string> document_type => label, for template checklists. Must be a fixed, stable key list. */
    public function types(): array;
    /** Documents on file for the client's portal contact: [type => ClientDocument{reference, label, expiresOn?, url?}] */
    public function forClient(Client $client): array;
    /** Store a client document uploaded by staff into the client master; returns reference */
    public function store(Client $client, string $type, UploadedFile $file, ?CarbonImmutable $expiresOn, Authenticatable $actor): string;
}
interface DeliverablePublisher {
    /** Store once; for 'deliverable' kind make it visible to the client contact in the host's files area. Returns reference. */
    public function publish(Client $client, UploadedFile $file, string $label, bool $visibleToClient, Authenticatable $actor): string;
    public function url(string $reference): ?string;
}
```
- **Client sync (decided):** package clients are created automatically from host clients. `timesheet_clients` gains `host_key string nullable unique`. `ClientDirectory::resolve()` creates/updates the package Client (name, code from host) and upserts its `timesheet_client_contacts` row. Default implementation: none (admin uses the existing client master as today). Command `timesheet:services:import-clients` calls `resolve()` for every host client returned by the adapter (Finhive: all users with the `client` role — 33 today). The service create wizard starts with a host-client picker backed by `search()`; Finhive also gets an "Add service" action on its own client (Users) screen that opens the wizard pre-filled.
- **Document types (decided):** the host owns a **fixed** type list. Finhive adds a `DocumentType` enum (e.g. trade_licence, vat_certificate, emirates_id, passport, registration_certificate, other — final list agreed during the Finhive task), switches `DocumentResource` `type` to a Select, and migrates existing free-text rows ("Certificate", "Registration Certificate", "TL", null) to keys (unmappable/null → `other`). Matching on onboarding is exact by key; a document of type `other` never satisfies a checklist item. Staff can still mark a request "received" manually by uploading via `DocumentStore::store()`.
- Default `DocumentStore`: package-local disk storage in `timesheet_client_documents` (so the package works standalone). Default `DeliverablePublisher`: stores on configured disk, `url()` via signed package route.
- **Finhive adapters** (in Finhive repo, `app/Timesheet/`): `FinhiveDocumentStore` maps to `App\Models\Document` (user_id = client contact, `expiry_date`); `FinhiveDeliverablePublisher` creates a `FileUpload` attached to the contact user with `can_download`, so it shows in `/files`.
- Expiring-document reminders (30/7 days) run through `DocumentStore::forClient()` expiry data. Finhive's existing `SendDocumentExpiryReminders` (30/15/7) overlaps — Finhive should disable its own or the package's via config `services.reminders.document_expiry.enabled` (decided at adapter time; default enabled in package).

## 7. Permissions

New capabilities added to `Capability` enum and `config('timesheet.permissions')`:
- `services.manage` → Admin: templates, add/edit services, assign staff, approve closure, discontinue, view change log, all services.
- `services.work` → Staff: My Work for services where they are assigned or reviewer; update stages, notes, documents, deliverables, request closure.
- `services.reports` → service reports/exports (admin report included).
- Client portal access is **not** a capability: a user sees services of clients where they are the `timesheet_client_contacts` contact. Nothing else.

Role table from FRD §2 maps exactly: staff only on own services (assigned or reviewer); change log only with `services.manage`.

## 8. Behaviour

### 8.1 Onboarding (FRD §4)
`ClientServiceService::create(actor, clientId, data)` in one transaction:
0. Resolve the client: from a host client key via `ClientDirectory::resolve()` (when bound), or an existing package client id.
1. Validate: assigned staff present and eligible (staff role filter from `RoleSettings`); custom field values against template field types/required.
2. Reject duplicate: an **active** service with same template (or same name for custom) and same client whose current open cycle covers the same period → `DomainException`.
3. Create Project (`name` = "{service name} – {client name}", code auto-generated `SVC-{id}`) with one Task "Service work"; add assigned staff + reviewer as project and task members (through existing `MasterDataService` paths, audited).
4. Create first cycle: compute period from start_date + frequency; due date from due rule (or admin-entered when no rule); stages copied from template (or custom list supplied in the form), planned dates = due date + offset; admin may edit before save.
5. Create document requests for checklist items not already valid on file (`DocumentStore::forClient`); expired ones become requests flagged "update".
6. Status active; after commit dispatch `ServiceAssigned` → notifies staff immediately.

Stages can be added/removed later on an open cycle (`addStage`), audited.

### 8.2 Recurring cycles
Daily command creates the next cycle when today ≥ next `period_start` for active recurring services (idempotent via unique key). One-off services have a single cycle. Service `end_date` stops generation.

### 8.3 Stage updates & delay rule
`CycleWorkService::updateStage(actor, stageId, status, actualDate, delayReason, explanation)`:
- Actual date not in the future (org timezone) and not earlier than the previous stage's actual date.
- Stage is **Delayed** when `actual_date > planned_date`, or `planned_date < today` and no actual date. Saving a delayed stage requires `delay_reason` + `delay_explanation`; a nightly pass marks overdue stages delayed (status only; reason is demanded on the next save).
- Changing a planned date or due date after onboarding requires a reason; `original_*` keeps the first value; every change appends `stage_date_changes`.

### 8.4 Closure
Staff `requestClosure` → status `closure_requested`, notifies admins. Admin `approveClosure` only if the `is_filing` stage has an actual date and at least one `deliverable` exists; otherwise `DomainException`. Admin can reject with a reason (back to open). When the last cycle of a non-recurring service closes, service becomes `completed`.

### 8.5 Reassignment
`reassign(actor, serviceId, newStaffId, newReviewerId?)`: updates service, swaps project/task membership (old staff removed only if they have no other role on it; their time entries untouched), open stages and pending reminders follow the new staff automatically because recipients are resolved at send time. Audited; history retained.

### 8.6 Discontinue / delete
Delete allowed only if the service has no stage updates, notes, deliverables or time entries; otherwise only `discontinue(reason)` (archives the project too).

### 8.7 Change log
All mutations go through `AuditLog` (`subject_type` ClientService / ServiceCycle / CycleStage …). Admin sees a read-only log per service. Staff and clients never see it.

## 9. Reminders (FRD §7)

Command `timesheet:services:remind` — host schedules it daily (morning, org timezone). Each trigger is a class implementing `ReminderTrigger` returning `(type, subject, recipients)`; dispatcher checks `reminder_log` for idempotency and `reminder_snoozes` for snoozable types, then sends a Laravel Notification via `database` + `mail` channels to host users.

| Type | Default timing | To | Snoozable |
|---|---|---|---|
| due_approaching | 15, 7, 2 days before cycle due | assigned staff | yes |
| due_missed | day after due, then daily until closed | staff + admins | no |
| stage_stale | morning after a planned stage date with no actual | staff | yes |
| client_info_pending | every 3 days while an `awaits_client=information` stage or document request is open | staff | yes |
| service_assigned / closure_requested | immediately (event) | staff / admins | n/a |
| client_documents_requested | on request, then every 3 days until received | client contact | n/a |
| client_deadline_upcoming | 15 and 7 days before, listing open document requests | client contact | n/a |
| client_approval_pending | when an `awaits_client=approval` stage starts, then every 2 days | client contact | n/a |
| client_document_expiring | 30 and 7 days before expiry | client contact | n/a |
| client_filed | immediately when a deliverable is published on a closed/filed cycle, with link | client contact | n/a |

- Timings are config defaults (`timesheet.services.reminders`) overridable per template in `reminder_settings`.
- "Admins" = users with `services.manage` (resolved via `RoleSettings`/permission query).
- Snooze: staff may snooze a snoozable in-app reminder up to 2 days (`snoozed_until ≤ now+2d` validated). Due/overdue alerts are not snoozable and cannot be switched off.
- Immediate notifications are dispatched after commit; mail implements `ShouldQueue` only if the host queue is not `sync` — works either way.

## 10. UI

### 10.1 Filament (admin + staff), registered by `TimesheetPlugin` under a "Services" navigation group
- **Service templates** resource (`services.manage`): fields repeater, stages repeater (name, offset, filing flag, awaits-client), documents checklist (options from `DocumentStore::types()`), due rule, reminder overrides.
- **Client services** resource (`services.manage`): list with filters (client, template, staff, status); create wizard (client → template or custom → fields → staff/reviewer → stages preview with computed dates → save); view page with cycles, stages, notes, deliverables, document requests, linked project hours (sum of time entries), change log tab; actions: reassign, add stage, discontinue, approve/reject closure.
- **My Work** page (`services.work`): open cycles where actor is staff/reviewer, sorted by due date, red badge when any stage delayed or due passed. Cycle detail: stage table with inline update form (status, actual date, delay reason/explanation appear when required), notes (share-with-client toggle, filing reference), upload client document (→ `DocumentStore::store`), upload working file / deliverable (→ `DeliverablePublisher`), request closure, snooze reminders.
- **Service reports** page (`services.reports`): admin dashboard (overdue cycles, due in 7 days, awaiting client info, documents expiring ≤30 days, open work by staff) + reports below.

All writes call package services; no direct Eloquent form saves.

### 10.2 Client portal (Livewire, optional)
Package registers Livewire components when Livewire is present: `timesheet-services::my-services`, `::action-needed`, `::notifications-bell`, `::notifications-list`. Plain Blade + Tailwind utility classes, views publishable (`vendor:publish --tag=timesheet-portal-views`) so Finhive restyles them with Flux. Host decides routes/layout (Finhive: a `/services` route inside its auth group, bell in its header).
- **My Services**: per service — Finhive contact (assigned staff name), status, next due date, stage tracker per cycle showing planned vs actual dates (delay reasons hidden).
- **Action needed**: open document requests, approval-awaiting stages, expiring documents (from `DocumentStore`), each with due date.
- **Notifications**: the contact's database notifications from this module, read/unread, mark read.
- Shared notes (`share_with_client`) appear on the cycle; internal notes never. Deliverable links via `DeliverablePublisher::url()` (Finhive → the `/files` item).
- Portal access check: authenticated user is contact of the client. No write actions exist.

## 11. Reports (FRD §8)
`ServiceReportService` with filters (date range, template, staff, client) and shared base queries; exports via openspout/dompdf reusing `export_limits`.
1. Compliance calendar — cycles by due date.
2. Delay report — stages delayed, with reasons, original vs actual planned dates (from `stage_date_changes`).
3. Staff workload — open cycles/stages per staff, plus logged hours from linked projects.
4. Client service register — services per client with status, staff, frequency.
5. Document expiry — from `DocumentStore` for clients with services.
6. On-time performance — % cycles filed on or before due date, by staff/service.

## 12. Configuration additions
```php
'features' => [..., 'services' => true, 'client_portal' => true],
'permissions' => [..., 'services_manage' => 'timesheet.services.manage', 'services_work' => 'timesheet.services.work', 'services_reports' => 'timesheet.services.reports'],
'services' => [
    'storage_disk' => 'local',
    'snooze_max_days' => 2,
    'reminders' => [ /* table in §9 as defaults */ ],
    'bindings' => ['document_store' => null, 'deliverable_publisher' => null], // host class names
],
```

## 13. Testing
Pest, in-memory SQLite + the existing MySQL group. Unit: due-rule calculator, period generation per frequency, delay evaluation, reminder triggers with a fixed `Clock`. Feature: each service method incl. every §9 key rule, permission matrix from FRD §2, reminder idempotency (run twice → one notification), snooze limits, portal component visibility (contact sees own, not others; no internal notes). Filament integration tests for resources/pages like existing ones. Finhive adapters get their own tests in Finhive.

## 14. Delivery
- Package: new minor version **v1.4.0**, docs updated (PRD scope, D16 in DECISIONS, README install steps for scheduler, contracts, portal components, permissions).
- Finhive: bump package, run migrations, add `DocumentType` enum + data migration + `DocumentResource` select, register the three adapters (`ClientDirectory`, `DocumentStore`, `DeliverablePublisher`), run `timesheet:services:import-clients`, add "Add service" action on the client screen, seed the three new permissions, schedule `timesheet:services:remind` and cycle generation, add `/services` route and bell to the portal layout, reconcile its own document-expiry reminder.

## 15. Builder's calls (decided by Claude, open to change)
- Due-rule format (§5.1), frequency set, `SVC-{id}` project codes, single "Service work" task per project.
- Duplicate-service definition (same template/name + same client + overlapping open period).
- "Client approval" is a staff-recorded stage; clients do not approve in the portal.
- Referral partner stored as free text in the package.
- Default document store/publisher for standalone hosts.
- Nightly auto-marking of overdue stages as Delayed; reason demanded on next save.
- One reminder command run daily; immediate events dispatched after commit.
- Third deliverable kind `draft` for client-approval files (visible to client, not counted for closure or "filed").
- `host_key` column on `timesheet_clients` for the client sync; `other` document type never satisfies a checklist item.

## 16. Decided by the user
- Approach A (contracts, host plugs in). Automatic one Project per service. Automatic client sync from host clients via `ClientDirectory`. Fixed document type list owned by the host (Finhive enum + migration).
