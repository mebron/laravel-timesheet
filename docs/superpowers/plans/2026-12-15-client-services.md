# Client Services, Onboarding & Work Tracking Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a Services module (templates, client services, work cycles, stages, reminders, client portal, reports) to `mebron/laravel-timesheet`, then wire it into Finhive through three host adapters.

**Architecture:** Package-owned domain under `Mebron\Timesheet\Services\…` namespaces (`src/Services/ClientServices/`), following the existing pattern: `final readonly` service classes with explicit `$actor`, `DB::transaction`, `WriteRateLimiter`, `AuditLog`, events after commit. Host coupling only through contracts in `src/Contracts/Services/` (`ClientDirectory`, `DocumentStore`, `DeliverablePublisher`). Filament pages/resources for admin/staff; optional Livewire components for the client portal. Each client service owns one auto-created timesheet Project + Task.

**Tech Stack:** PHP 8.4, Laravel 13, Filament 5, Livewire 4, Pest 4, openspout, dompdf. Finhive: Laravel 13, Filament 5, Flux 2, spatie/laravel-permission.

**Spec:** `docs/superpowers/specs/2026-12-15-client-services-design.md` (read it before any task; section numbers below refer to it).

## Global Constraints

- Package repo `E:\packages\laravel-timesheet`, branch `feature/client-services` from `main`. Finhive repo `E:\wamp\www\finhive`, branch `feature/client-services` from `master`.
- Every PHP file starts `declare(strict_types=1);`. Package classes `final` (services `final readonly`), namespace `Mebron\Timesheet\…`.
- All tables prefixed `timesheet_`; host user FKs via `HostUser::foreignKeyDefinition()` + `addForeignKey()`; datetimes stored UTC; date math uses `config('timesheet.timezone')` and the `Clock` contract (never `now()` directly in services).
- UI never writes models directly; it calls service classes. Deny by default through `TimesheetAccess::allows()`.
- Core must boot without Filament and without Livewire (guard with `class_exists`).
- New capabilities: `ServicesManage = 'services_manage'`, `ServicesWork = 'services_work'`, `ServicesReports = 'services_reports'`; default abilities `timesheet.services.manage`, `timesheet.services.work`, `timesheet.services.reports`.
- Snooze max 2 days; due-date/overdue alerts never snoozable.
- Package verification per task: `composer test -- --filter=<Test>`; before each package commit at the end of a task, `composer lint` and `composer analyse` must pass. Finhive: `php -d memory_limit=512M artisan test --filter=<Test>` and `php vendor/bin/pint --dirty`.
- Release as package **v1.4.0**.

## Review Focus

1. **Organization timezone at day boundaries** — a stage updated at 23:30 Dubai time must use the Dubai date for "actual date not in future" and delay checks. Test in Task 7 with `TestClock` at `2026-12-15 20:30 UTC` (= 00:30 Dubai 16th).
2. **Month-end due-rule arithmetic** — period end 31 Jan + 1 month must give 28/29 Feb (no overflow into March). Test in Task 4.
3. **Reminder command run twice the same day** — must send exactly one notification per (type, subject, recipient, day). Test in Task 11.
4. **Reassignment mid-cycle** — next reminder goes to the new staff only; old staff loses project membership but keeps their time entries. Test in Task 9.
5. **Portal isolation** — a client contact must never see another client's services, internal notes, working files or delay explanations, even by passing an id to the Livewire component. Test in Task 18.

---

## Part A — Package

### Task 1: Configuration, capabilities, user labels, scope decision

**Files:**
- Modify: `config/timesheet.php`, `src/Enums/Capability.php`, `src/TimesheetServiceProvider.php` (validation of new groups), `src/Support/HostUser.php`, `src/Filament/Resources/MasterResource.php:270-280` (use new label helper), `docs/DECISIONS.md`, `docs/PRD.md`
- Test: `tests/Feature/ProviderTest.php`, `tests/Feature/ServicesConfigTest.php`

**Interfaces:**
- Produces: `Capability::ServicesManage|ServicesWork|ServicesReports`; config keys `timesheet.features.services` (bool, default true), `timesheet.features.client_portal` (bool, default true), `timesheet.permissions.services_manage|services_work|services_reports`, `timesheet.services` = `['storage_disk' => 'local', 'snooze_max_days' => 2, 'bindings' => ['client_directory' => null, 'document_store' => null, 'deliverable_publisher' => null], 'reminders' => [...]]` with reminder defaults exactly:
  ```php
  'due_approaching' => [15, 7, 2], 'due_missed_repeat_days' => 1, 'client_info_pending_every' => 3,
  'client_documents_requested_every' => 3, 'client_deadline_upcoming' => [15, 7],
  'client_approval_pending_every' => 2, 'client_document_expiring' => [30, 7], 'document_expiry_enabled' => true,
  ```
- Produces: `HostUser::label(Model $user): string` — `name` attribute, else `email`, else `#{key}`.

- [ ] **Step 1: Write failing tests** — `it('accepts the default services configuration')` boots the provider with defaults; `it('rejects an invalid services configuration')` sets `timesheet.services.snooze_max_days` to `0` and expects `InvalidArgumentException` mentioning `[timesheet.services]`; `it('rejects unknown binding classes')` sets `bindings.document_store` to `'Nope\\Missing'` and expects the same exception; `it('labels host users by name then email then key')`.
- [ ] **Step 2: Run** `composer test -- --filter="ServicesConfigTest|ProviderTest"` — Expected: FAIL.
- [ ] **Step 3: Implement.** Extend `validateConfiguration` with a `'services'` case: `storage_disk` non-empty string, `snooze_max_days` int 1–2, each binding null or an existing class name, reminder arrays of positive ints, `document_expiry_enabled` bool. Add enum cases. Extract MasterResource's name/email label logic into `HostUser::label()` and call it there.
- [ ] **Step 4: Docs.** Add row **D16** to `docs/DECISIONS.md`: "Client services module and read-only client portal components (reverses PRD exclusion of customer portal/client login). Clients see only services of clients where they are the contact." Edit PRD scope lines 19 and 27 to match.
- [ ] **Step 5: Run** the filter again plus `composer test` — Expected: all PASS.
- [ ] **Step 6: Commit** `git commit -m "Add services configuration, capabilities and scope decision"`

### Task 2: Schema, enums and models

**Files:**
- Create: `database/migrations/2026_12_15_000005_create_timesheet_service_catalogue.php`, `…_000006_create_timesheet_client_services.php`, `…_000007_create_timesheet_service_reminders.php`
- Create enums in `src/Enums/Services/`: `Frequency` (one_off, monthly, quarterly, half_yearly, yearly), `FieldType` (text, number, date, select, boolean), `ServiceStatus` (active, discontinued, completed), `CycleStatus` (open, closure_requested, closed), `StageStatus` (pending, in_progress, done, delayed), `DelayReason` (client_delay, missing_documents, workload, system_issue, other), `AwaitsClient` (information, approval), `DeliverableKind` (working_file, draft, deliverable), `DocumentRequestStatus` (requested, received, waived), `DueAnchor` (period_end, fy_end, start_date), `DueUnit` (days, months)
- Create models in `src/Models/Services/`: `ServiceTemplate`, `TemplateField`, `TemplateStage`, `TemplateDocument`, `ClientService`, `ServiceCycle`, `CycleStage`, `StageDateChange`, `CycleNote`, `CycleDeliverable`, `DocumentRequest`, `ClientDocument` (default store table), `ReminderSnooze`, `ReminderLog`
- Create factories: `database/factories/Services/ServiceTemplateFactory.php`, `ClientServiceFactory.php`, `ServiceCycleFactory.php`, `CycleStageFactory.php`
- Modify: `src/Models/Client.php` (add `host_key` cast/fillable guard, `services()` HasMany, `contact()` helper returning host user or null), `tests/Fixtures/Models/HostEmployee.php` (add `Notifiable`), `tests/RecordsFixture.php` (add `name`, `email` nullable columns to `fixture_employees`; create Laravel `notifications` table)
- Test: `tests/Integration/ServicesSchemaTest.php`

**Interfaces:**
- Tables and columns exactly as spec §5 plus: `timesheet_clients.host_key string(191) nullable unique`; `timesheet_client_documents (id, client_id, type, label, path, disk, expires_on date nullable, uploaded_by, timestamps)`; `timesheet_client_services.project_id unique FK`; `timesheet_service_cycles` unique `(client_service_id, period_start)`; `timesheet_reminder_log` unique `(reminder_type, subject_type, subject_id, recipient_id, sent_on)`.
- Template `due_rule` and service `due_rule` JSON shape: `{"anchor": DueAnchor, "offset": int, "unit": DueUnit}`; service also has `fy_end_month` int 1–12 nullable (in `field_values` is ambiguous — store as column).
- Relations (all typed generics): `ServiceTemplate::fields()/stages()/documents()` HasMany ordered by `position`; `ClientService::client()/template()/project()` BelongsTo, `cycles()` HasMany, `assignee()/reviewer()` BelongsTo host model via `HostUser::model()::class`; `ServiceCycle::service()/stages()/notes()/deliverables()/documentRequests()`; `CycleStage::cycle()/dateChanges()`.
- Every model uses `UsesUtcTimestamps` and casts enums/dates.

- [ ] **Step 1: Write failing test** `it('migrates and rolls back the services schema')` — RecordsFixture up; assert `Schema::hasTable()` for all 15 new tables and `Schema::hasColumn('timesheet_clients','host_key')`; create a template→service→cycle→stage chain with factories and assert relations resolve; fixture down; assert tables gone. Add `->group('database')` variant like existing `DatabaseTest`.
- [ ] **Step 2: Run** `composer test -- --filter=ServicesSchemaTest` — Expected: FAIL.
- [ ] **Step 3: Implement** migrations (with `down()`), enums, models, factories.
- [ ] **Step 4: Run** filter, then full `composer test` — Expected: PASS (existing tests unaffected by fixture column additions).
- [ ] **Step 5: Commit** `git commit -m "Add services schema, enums and models"`

### Task 3: Host contracts and default implementations

**Files:**
- Create: `src/Contracts/Services/ClientDirectory.php`, `DocumentStore.php`, `DeliverablePublisher.php`; `src/Data/Services/ClientDocumentData.php`; `src/Services/ClientServices/Defaults/NullClientDirectory.php`, `LocalDocumentStore.php`, `LocalDeliverablePublisher.php`; `src/Http/Controllers/ServiceFileController.php`; `routes/services.php`
- Modify: `src/TimesheetServiceProvider.php` (bind contracts from `timesheet.services.bindings.*` or defaults; load routes)
- Test: `tests/Feature/Services/ContractsTest.php`

**Interfaces:**
- `ClientDirectory::search(string $term, int $limit = 50): array<string,string>`; `ClientDirectory::resolve(string|int $hostKey, Authenticatable $actor): Client`; `ClientDirectory::all(): iterable<string|int>` (used by import command). Null impl: `search` returns `[]`, `resolve` throws `DomainException('No client directory is configured.')`, `all` yields nothing.
- `final readonly class ClientDocumentData { __construct(public string $reference, public string $type, public string $label, public ?CarbonImmutable $expiresOn, public ?string $url) }` with `isValidOn(CarbonImmutable $date): bool` (no expiry or expiry ≥ date).
- `DocumentStore::types(): array<string,string>`; `forClient(Client $client): list<ClientDocumentData>`; `store(Client $client, string $type, UploadedFile $file, ?CarbonImmutable $expiresOn, Authenticatable $actor): string`.
- `DeliverablePublisher::publish(Client $client, UploadedFile $file, string $label, bool $visibleToClient, Authenticatable $actor): string`; `url(string $reference): ?string`.
- Local defaults store under `timesheet/clients/{clientId}/…` on `timesheet.services.storage_disk`; `LocalDocumentStore::types()` returns `config('timesheet.services.document_types', [])` (add that key, default `[]`, validated as `array<string,string>`). URLs are temporary signed routes `timesheet.services.file` (`GET /timesheet/services/files/{kind}/{id}`, middleware `signed` + `auth:{guard}`), controller rechecks that actor is the client contact or has `services_manage`/is assignee.

- [ ] **Step 1: Write failing tests** — container resolves defaults when bindings null; resolves a configured class when set; `LocalDocumentStore::store()` writes file to fake disk and `forClient()` returns it with expiry; `LocalDeliverablePublisher::url()` returns a signed URL; unsigned request → 403; signed request by an unrelated user → 403; `NullClientDirectory::resolve()` throws.
- [ ] **Step 2: Run** `composer test -- --filter=ContractsTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add host contracts for client services with local defaults"`

### Task 4: Period and due-date calculation

**Files:**
- Create: `src/Support/Services/Period.php`, `src/Support/Services/PeriodCalculator.php`, `src/Support/Services/DueDateCalculator.php`
- Test: `tests/Unit/Services/PeriodCalculatorTest.php`, `tests/Unit/Services/DueDateCalculatorTest.php` (add `'Unit'` to `tests/Pest.php` TestCase dirs if absent)

**Interfaces:**
- `final readonly class Period { __construct(public CarbonImmutable $start, public CarbonImmutable $end, public string $label) }`
- `PeriodCalculator::periodContaining(Frequency $f, CarbonImmutable $date): Period` — calendar-aligned: monthly = month; quarterly = calendar quarter; half_yearly = Jan–Jun / Jul–Dec; yearly = calendar year; one_off = `[date, date]`. Labels: `"Jan 2026"`, `"Q1 2026"`, `"H1 2026"`, `"2026"`, `"One-off"`.
- `PeriodCalculator::next(Frequency $f, Period $p): ?Period` (null for one_off).
- `DueDateCalculator::dueDate(array $rule, Period $period, CarbonImmutable $serviceStart, ?int $fyEndMonth): ?CarbonImmutable` — anchor `period_end` → `$period->end`; `fy_end` → last day of `fyEndMonth` in the period's year (period end's year); `start_date` → `$serviceStart`; then add offset with `addDays` / `addMonthsNoOverflow`. Returns null when `$rule === []` or fy_end without month.
- `DueDateCalculator::stagePlannedDate(CarbonImmutable $due, ?int $offsetDays): ?CarbonImmutable`.

- [ ] **Step 1: Write failing tests** with these exact cases:
  - quarterly containing 2026-05-10 → `2026-04-01..2026-06-30`, label `Q2 2026`; next → Q3.
  - VAT rule `{period_end, 28, days}` on Q2 2026 → `2026-07-28`.
  - Corporate tax `{fy_end, 9, months}`, fyEndMonth 12, yearly 2026 → `2027-09-30`.
  - `{period_end, 1, months}` on Jan 2026 → `2026-02-28` (Review Focus 2).
  - stage offset −7 on due `2026-07-28` → `2026-07-21`; null offset → null.
- [ ] **Step 2: Run** `composer test -- --filter="PeriodCalculatorTest|DueDateCalculatorTest"` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add period and due-date calculators"`

### Task 5: Service template management

**Files:**
- Create: `src/Services/ClientServices/ServiceAccess.php`, `src/Services/ClientServices/TemplateService.php`, `src/Data/Services/TemplateData.php`
- Test: `tests/Feature/Services/TemplateServiceTest.php`

**Interfaces:**
- `ServiceAccess` (final readonly, wraps `TimesheetAccess`): `canManage(Authenticatable): bool`, `canWork(Authenticatable): bool`, `canReport(Authenticatable): bool`, `authorizeManage(Authenticatable): void` (throws `AuthorizationException`), `worksOn(Authenticatable, ClientService): bool` (canManage, or canWork and actor is assignee or reviewer), `authorizeWork(Authenticatable, ClientService): void`, `isContactOf(Authenticatable, Client): bool` (row in `timesheet_client_contacts`), `admins(): Collection<Model>` (host users with `services_manage`: spatie → `permission()` scope; gate → users from `RoleSettingsService::users()` filtered by `allows`).
- `TemplateData::fromArray(array $data): self` validates: `name` required ≤255, `code` required ≤64 unique among templates, `frequency` Frequency, `description` nullable, `is_custom` bool, `due_rule` null or valid shape, `fields[]` (`key` snake_case unique, `label`, `type` FieldType, `options` list<string> required when select, `required` bool), `stages[]` (≥1; `name`, `offset_days` int|null, `is_filing` bool, `awaits_client` AwaitsClient|null; exactly one `is_filing`), `documents[]` (`document_type` must be a key of `DocumentStore::types()`, `label`, `required`), `reminder_settings` subset of `timesheet.services.reminders` keys. Throws `ValidationException`.
- `TemplateService::save(Authenticatable $actor, ?int $id, TemplateData $data): ServiceTemplate` — replaces child rows inside transaction, positions from array order, audited `created`/`updated`. `archive(Authenticatable $actor, int $id): void`.

- [ ] **Step 1: Write failing tests** — non-manager → `AuthorizationException`; saves VAT template with 2 fields, 7 FRD example stages (offsets null,null,null,−7,−5,−2,null; filing on "Filed / submitted"; `awaits_client` information on "Information requested", approval on "Client approval") and one document; second save replaces stages; zero or two filing stages → `ValidationException`; select field without options → `ValidationException`; unknown document type → `ValidationException`; audit rows exist.
- [ ] **Step 2: Run** `composer test -- --filter=TemplateServiceTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add service templates and services access checks"`

### Task 6: Onboarding a client service

**Files:**
- Create: `src/Services/ClientServices/OnboardingService.php`, `src/Services/ClientServices/CycleFactory.php`, `src/Data/Services/OnboardingData.php`, `src/Events/Services/ServiceAssigned.php`
- Modify: `src/Services/MasterDataService.php` (add internal `createServiceProject(Authenticatable $actor, Client $client, string $name, string $code, array $memberIds): Project` that creates project + task "Service work" + memberships without the `timesheet.manage` check, audited — services_manage authorizes it)
- Test: `tests/Feature/Services/OnboardingTest.php`

**Interfaces:**
- `OnboardingData` fields: `?string hostClientKey`, `?int clientId` (exactly one required), `?int templateId`, `string name` (defaults to template name), `CarbonImmutable startDate`, `?CarbonImmutable endDate`, `Frequency frequency`, `int assignedUserId`, `?int reviewerUserId`, `?string referralPartner`, `?string remarks`, `array fieldValues`, `?array dueRule`, `?int fyEndMonth`, `?CarbonImmutable dueDateOverride` (required when no rule), `list<array{name,planned_date?,offset_days?,is_filing,awaits_client?}> stages` (template stages pre-filled by UI; required ≥1, exactly one filing).
- `OnboardingService::preview(OnboardingData): array{period: Period, due_date: ?CarbonImmutable, stages: list<array>}` (no writes; used by wizard).
- `OnboardingService::create(Authenticatable $actor, OnboardingData $data): ClientService` — steps exactly as spec §8.1 (0–6): client via `ClientDirectory::resolve()` or id; assignee eligible via `RoleSettingsService::users()` and required; field values validated against template fields; duplicate check (active service, same client, same template id — or same name when custom — whose open cycle has `period_start` equal to the new first period's start) → `DomainException('duplicate_service')`; project name `"{service} – {client}"`, code `SVC-{serviceId}` (create service row first, then project, then set `project_id`); members = assignee + reviewer; first cycle via `CycleFactory::create(ClientService, Period): ServiceCycle` (computes due date, copies stages with planned + original planned dates, creates document requests for template documents not valid on file per `DocumentStore::forClient()` at due date). `ServiceAssigned` (serviceId, assigneeId) dispatched after commit.
- `CycleFactory` is reused by Task 10.

- [ ] **Step 1: Write failing tests** — creates service, project `SVC-1` with task "Service work", assignee+reviewer are project and task members, cycle Q2 2026 due 2026-07-28, stage "Review" planned 2026-07-21; missing assignee → `ValidationException`; duplicate for same client/period → `DomainException`; template document already on file and unexpired → no request; expired → request created; `ServiceAssigned` dispatched (`Event::fake`) only after commit; custom stages (no template) accepted; non-manager → `AuthorizationException`; `hostClientKey` path calls a fake `ClientDirectory` bound in the test.
- [ ] **Step 2: Run** `composer test -- --filter=OnboardingTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add client service onboarding with linked timesheet project"`

### Task 7: Stage updates, delay rule and date changes

**Files:**
- Create: `src/Services/ClientServices/StageService.php`, `src/Support/Services/DelayEvaluator.php`
- Test: `tests/Feature/Services/StageServiceTest.php`, `tests/Unit/Services/DelayEvaluatorTest.php`

**Interfaces:**
- `DelayEvaluator::isDelayed(?CarbonImmutable $planned, ?CarbonImmutable $actual, CarbonImmutable $today): bool` — `actual > planned`, or `planned < today` and actual null.
- `StageService::update(Authenticatable $actor, int $stageId, StageStatus $status, ?CarbonImmutable $actualDate, ?DelayReason $reason, ?string $explanation): CycleStage` — `authorizeWork`; cycle must be `open`; today = Clock in org timezone; `actualDate > today` → `ValidationException` (`actual_date`); actual earlier than previous stage's actual → `ValidationException`; if delayed (evaluator) then status stored `delayed` unless `done` with actual date (keep `done` but record delay), and reason+explanation (≥10 chars) required; log `StageDateChange` for actual changes with reason; audit.
- `StageService::changePlannedDate(Authenticatable $actor, int $stageId, CarbonImmutable $date, string $reason): void` and `changeDueDate(Authenticatable $actor, int $cycleId, CarbonImmutable $date, string $reason): void` — reason required; `original_*` untouched; `StageDateChange` row.
- `StageService::addStage(Authenticatable $actor, int $cycleId, string $name, ?CarbonImmutable $planned, int $afterPosition): CycleStage` — manage or work; renumbers positions.
- `StageService::markOverdueDelayed(CarbonImmutable $today): int` — sets `delayed` on stages with planned < today, no actual, status not done; returns count. No reason required here.

- [ ] **Step 1: Write failing tests** — future actual date rejected; earlier-than-previous rejected; late actual without reason → `ValidationException`, with reason → saved `delayed` + history; on-time actual → `done`; planned-date change without reason rejected, with reason keeps `original_planned_date`; unassigned staff → `AuthorizationException`; reviewer allowed; **Review Focus 1**: `TestClock` `2026-12-15T20:30:00Z`, timezone `Asia/Dubai`, actual `2026-12-16` accepted; `markOverdueDelayed` count.
- [ ] **Step 2: Run** `composer test -- --filter="StageServiceTest|DelayEvaluatorTest"` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add stage updates with delay rule and date history"`

### Task 8: Notes, document requests and deliverables

**Files:**
- Create: `src/Services/ClientServices/CycleContentService.php`, `src/Events/Services/DocumentsRequested.php`, `DraftPublished.php`, `DeliverablePublished.php`
- Test: `tests/Feature/Services/CycleContentTest.php`

**Interfaces:**
- `addNote(Authenticatable $actor, int $cycleId, string $body, ?string $filingReference, bool $shareWithClient): CycleNote`
- `requestDocuments(Authenticatable $actor, int $cycleId, list<array{document_type:string,label:string}> $items): void` → dispatches `DocumentsRequested(cycleId, requestIds)` after commit.
- `receiveDocument(Authenticatable $actor, int $requestId, UploadedFile $file, ?CarbonImmutable $expiresOn): DocumentRequest` → `DocumentStore::store()`, sets `received`, `host_document_reference`.
- `waiveDocument(Authenticatable $actor, int $requestId, string $reason): void`
- `uploadFile(Authenticatable $actor, int $cycleId, DeliverableKind $kind, string $label, UploadedFile $file): CycleDeliverable` → `DeliverablePublisher::publish($client, $file, $label, visibleToClient: $kind !== WorkingFile, $actor)`; dispatch `DraftPublished` for draft, `DeliverablePublished` for deliverable.
- All `authorizeWork`, audited, rate-limited.

- [ ] **Step 1: Write failing tests** — note stored with share flag; working file published with `visibleToClient=false` (fake publisher records calls); draft dispatches `DraftPublished` not `DeliverablePublished`; received document goes through `DocumentStore::store` and request becomes `received`; unassigned staff denied.
- [ ] **Step 2: Run** `composer test -- --filter=CycleContentTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add cycle notes, document requests and deliverables"`

### Task 9: Closure, reassignment, discontinue and delete

**Files:**
- Create: `src/Services/ClientServices/LifecycleService.php`, `src/Events/Services/ClosureRequested.php`
- Test: `tests/Feature/Services/LifecycleTest.php`

**Interfaces:**
- `requestClosure(Authenticatable $actor, int $cycleId): void` (work) → `closure_requested`, `ClosureRequested` event.
- `approveClosure(Authenticatable $actor, int $cycleId): void` (manage) — requires filing stage `actual_date` and ≥1 `deliverable`-kind file else `DomainException('closure_requirements')`; sets closed; if service frequency one_off → service `completed`.
- `rejectClosure(Authenticatable $actor, int $cycleId, string $reason): void` → back to `open`, note stored internal.
- `reassign(Authenticatable $actor, int $serviceId, int $assigneeId, ?int $reviewerId): void` — swap project/task membership (remove old only if not still assignee/reviewer), `ServiceAssigned` for new assignee, audit with previous ids.
- `discontinue(Authenticatable $actor, int $serviceId, string $reason): void` — status, reason, timestamp; open cycles closed with note; project archived via `MasterDataService`.
- `delete(Authenticatable $actor, int $serviceId): void` — only if no stage has actual date, no notes, no files, no time entries on its project; else `DomainException('service_has_activity')`; deletes service, cycles, project, task.

- [ ] **Step 1: Write failing tests** — approve without filing date fails; with filing date but only a draft fails; with deliverable passes; one-off becomes completed; staff cannot approve; reject returns to open; **Review Focus 4**: reassign → old user removed from project/task members, old user's `TimeEntry` rows untouched, new user is member; discontinue requires reason; delete blocked by a note; delete allowed on untouched service removes project.
- [ ] **Step 2: Run** `composer test -- --filter=LifecycleTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add closure approval, reassignment and discontinuation"`

### Task 10: Daily maintenance command (cycle generation + overdue marking)

**Files:**
- Create: `src/Commands/ServicesDailyCommand.php` (`timesheet:services:daily`), `src/Services/ClientServices/CycleGenerator.php`
- Modify: `src/TimesheetServiceProvider.php` (register command)
- Test: `tests/Feature/Services/DailyCommandTest.php`

**Interfaces:**
- `CycleGenerator::generate(CarbonImmutable $today): int` — for active recurring services: latest cycle's `PeriodCalculator::next()`; create when `today >= next.start` and (`end_date` null or `next.start <= end_date`); uses `CycleFactory::create`; unique key makes rerun safe (catch unique violation). Stages copied from the template if present, else from the previous cycle (names, offsets via previous planned-vs-due difference, flags).
- Command runs `generate()` then `StageService::markOverdueDelayed()`; prints counts; exit 0.

- [ ] **Step 1: Write failing tests** — monthly service with Jan cycle, clock 2026-02-01 → Feb cycle created with due date from rule; run twice → still one; service ended 2026-01-31 → none; one-off → none; overdue stage becomes `delayed`.
- [ ] **Step 2: Run** `composer test -- --filter=DailyCommandTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add daily cycle generation and overdue stage marking"`

### Task 11: Reminders and notifications

**Files:**
- Create: `src/Notifications/Services/ServiceReminder.php` (single notification class; `via` = `['database','mail']`; `toArray` = `['module'=>'timesheet_services','type'=>…,'title'=>…,'body'=>…,'url'=>?…,'subject_type'=>…,'subject_id'=>…]`; `toMail` = MailMessage with same title/body/action)
- Create: `src/Services/ClientServices/Reminders/ReminderType.php` (enum of the 10 types in spec §9 with `isSnoozable(): bool` — true only for `due_approaching`, `stage_stale`, `client_info_pending`), `Reminder.php` (DTO: type, subject Model, recipients list<Model>, title, body, ?url), `ReminderTrigger.php` (interface `collect(CarbonImmutable $today): iterable<Reminder>`), one class per scheduled trigger in `Reminders/Triggers/`: `DueApproaching`, `DueMissed`, `StageStale`, `ClientInfoPending`, `ClientDocumentsRequested`, `ClientDeadlineUpcoming`, `ClientApprovalPending`, `ClientDocumentExpiring`
- Create: `src/Services/ClientServices/Reminders/ReminderDispatcher.php`, `SnoozeService.php`, `src/Listeners/Services/SendImmediateReminders.php` (handles `ServiceAssigned`, `ClosureRequested`, `DocumentsRequested`, `DraftPublished`, `DeliverablePublished`), `src/Commands/ServicesRemindCommand.php` (`timesheet:services:remind`)
- Modify: provider (register listener + command), `lang/en/services.php` (all reminder titles/bodies)
- Test: `tests/Feature/Services/RemindersTest.php`

**Interfaces:**
- Timings resolved per service: template `reminder_settings[key]` ?? `config('timesheet.services.reminders.'.key)`.
- Trigger rules (today = org-tz date): DueApproaching: open cycle `due_date - today ∈ due_approaching` → assignee. DueMissed: open/closure_requested cycle with `today > due_date` and `(today - due_date - 1) % due_missed_repeat_days == 0` → assignee + `ServiceAccess::admins()`. StageStale: stage planned = today−1, no actual → assignee. ClientInfoPending: cycle with requested document request or in-progress `awaits_client=information` stage, days since oldest request `% every == 0`, > 0 → assignee. ClientDocumentsRequested: requested docs, days since `requested_at` `% every == 0`, > 0 → client contact (day 0 is sent immediately by listener). ClientDeadlineUpcoming: `due - today ∈ [15,7]` → contact, body lists open document request labels. ClientApprovalPending: latest draft on cycle whose approval stage not done, days since draft `% every == 0`, >0 → contact. ClientDocumentExpiring (when `document_expiry_enabled`): for clients with active services, `DocumentStore::forClient()` docs with `expiresOn - today ∈ [30,7]` → contact.
- `ReminderDispatcher::send(Reminder $r, CarbonImmutable $today): int` — per recipient: skip if snoozed (snoozable only) or `ReminderLog` row exists for today (insert-or-ignore first, send only if inserted); returns sent count. Recipients resolved at send time from current service assignee (reassignment safe). Contacts with no host user are skipped.
- `SnoozeService::snooze(Authenticatable $actor, string $notificationId, CarbonImmutable $until): void` — notification must belong to actor and be a snoozable type; `until ≤ now + snooze_max_days` else `ValidationException`; writes `reminder_snoozes` keyed `"{type}:{subject_type}:{subject_id}"`.
- Command: run all triggers through dispatcher, print total; exit 0.

- [ ] **Step 1: Write failing tests** (`Notification::fake`, `TestClock`):
  - due 2026-07-28: clock 2026-07-13 → assignee gets `due_approaching`; 2026-07-14 → nothing; 2026-07-29 → assignee and admin get `due_missed`; 2026-07-30 → again.
  - **Review Focus 3:** run command twice on 2026-07-13 → exactly one notification.
  - snooze 3 days → `ValidationException`; snooze 2 days on `due_approaching` suppresses next day; snooze on `due_missed` → `ValidationException`.
  - after reassignment, `due_approaching` goes to new assignee only.
  - client contact gets `client_documents_requested` immediately on `requestDocuments` and again on day 3, not day 2.
  - `DraftPublished` → contact gets `client_approval_pending`; `DeliverablePublished` → `client_filed` with url.
  - `ServiceAssigned` → assignee; `ClosureRequested` → admins.
  - document expiring in 30 days → contact notified; `document_expiry_enabled=false` → none.
- [ ] **Step 2: Run** `composer test -- --filter=RemindersTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add service reminders, notifications and snoozing"`

### Task 12: Read queries (My Work, service detail, portal, change log)

**Files:**
- Create: `src/Services/ClientServices/ServiceQueries.php`, `src/Data/Services/PortalServiceView.php`, `PortalActionItem.php`
- Test: `tests/Feature/Services/ServiceQueriesTest.php`

**Interfaces:**
- `myWork(Authenticatable $actor): Collection<ServiceCycle>` — open/closure_requested cycles where actor is assignee or reviewer, eager-loaded service.client and stages, ordered by `due_date` asc; each cycle exposes computed `isFlagged(CarbonImmutable $today): bool` (any delayed stage or due passed).
- `forManager(Authenticatable $actor, array $filters): Builder<ClientService>` (client_id, template_id, assigned_user_id, status).
- `changeLog(Authenticatable $actor, ClientService $s): Collection<AuditEvent>` — manage only; events for the service, its cycles, stages, notes, deliverables, document requests.
- `hoursLogged(ClientService $s): int` — sum `duration_seconds` of finalized entries on the service's project.
- `portalServices(Authenticatable $contact): list<PortalServiceView>` — only clients where contact; per service: name, contact staff label (`HostUser::label`), status, next due date, cycles with stages `(name, planned, actual, status)` — **no** delay reasons/explanations; shared notes only; files of kind draft/deliverable with `DeliverablePublisher::url()`.
- `portalActions(Authenticatable $contact, CarbonImmutable $today): list<PortalActionItem>` — `(kind: documents_requested|approval_pending|document_expiring, label, dueDate, serviceName)`.

- [ ] **Step 1: Write failing tests** — My Work ordering and flag; reviewer sees cycle, unrelated staff doesn't; change log denied to staff; hours sum excludes running timers; portal view hides internal note, working file and delay explanation and shows shared note + draft; contact of client A gets nothing for client B; actions list includes requested document and pending approval.
- [ ] **Step 2: Run** `composer test -- --filter=ServiceQueriesTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add service queries for staff, admin and portal views"`

### Task 13: Service reports and exports

**Files:**
- Create: `src/Services/ClientServices/ServiceReportService.php`, `src/Data/Services/ServiceReportFilters.php`, `src/Enums/Services/ServiceReport.php` (compliance_calendar, delay, staff_workload, client_register, document_expiry, on_time), `src/Exports/Services/ServiceReportDownload.php`, `resources/views/exports/service-report.blade.php`
- Test: `tests/Feature/Services/ServiceReportsTest.php`

**Interfaces:**
- `ServiceReportFilters::fromArray(array)`: `from`, `to` (dates, ≤ `export_limits.max_days` apart), `templateId`, `assignedUserId`, `clientId` (all optional).
- `ServiceReportService::dashboard(Authenticatable $actor, CarbonImmutable $today): array{overdue:int, due_7:int, awaiting_client:int, docs_expiring_30:int, open_by_staff: array<string,int>}`.
- `ServiceReportService::rows(Authenticatable $actor, ServiceReport $report, ServiceReportFilters $f): array{columns: list<string>, rows: list<list<scalar|null>>}` — columns per report: compliance_calendar `[Due date, Client, Service, Period, Staff, Status]`; delay `[Client, Service, Period, Stage, Original planned, Planned, Actual, Days late, Reason, Explanation]`; staff_workload `[Staff, Open cycles, Delayed stages, Due in 7 days, Hours logged]`; client_register `[Client, Service, Frequency, Staff, Reviewer, Status, Start, End]`; document_expiry `[Client, Document, Expires on, Days left]`; on_time `[Staff, Service, Closed cycles, On time, %]` (on time = filing stage actual ≤ due_date).
- `ServiceReportDownload::xlsx|pdf(Authenticatable, ServiceReport, ServiceReportFilters): StreamedResponse` reusing openspout/dompdf like `ReportDownload`, enforcing `max_rows`/`pdf_max_rows`; requires `services_reports`.

- [ ] **Step 1: Write failing tests** — dashboard counts on a seeded set (1 overdue, 1 due in 5 days, 1 awaiting client); delay report uses original planned date; on-time % = 50 for one on-time and one late cycle; non-reporter denied; xlsx download streams with header row; range over max_days → `ValidationException`.
- [ ] **Step 2: Run** `composer test -- --filter=ServiceReportsTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add service reports and exports"`

### Task 14: Filament — Service templates resource

**Files:**
- Create: `src/Filament/Resources/Services/ServiceTemplateResource.php` + `Pages/ListServiceTemplates.php`, `CreateServiceTemplate.php`, `EditServiceTemplate.php`
- Modify: `src/Filament/TimesheetPlugin.php` (register when `features.services`; navigation group `__('timesheet::services.nav_group')` = "Services"), `lang/en/services.php`
- Test: `tests/Filament/Services/TemplateResourceTest.php`

**Interfaces:**
- Form: name, code, frequency, description, due rule (anchor/offset/unit, nullable section), Repeater `fields`, Repeater `stages` (reorderable), Repeater `documents` (Select options `DocumentStore::types()`), reminder overrides (KeyValue limited to config keys). Create/Edit pages override `handleRecordCreation/Update` to call `TemplateService::save` with `TemplateData::fromArray`. `canAccess`/`canViewAny` → `ServiceAccess::canManage`. Table hides `is_custom`; archive action.

- [ ] **Step 1: Write failing Livewire tests** — manager sees list; staff gets 403; create form with 2 stages (one filing) saves through service (assert stage rows); validation error surfaces on two filing stages.
- [ ] **Step 2: Run** `composer test -- --filter=TemplateResourceTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add Filament service templates resource"`

### Task 15: Filament — Client services resource (wizard, view, admin actions)

**Files:**
- Create: `src/Filament/Resources/Services/ClientServiceResource.php`, `Pages/ListClientServices.php`, `Pages/CreateClientService.php` (wizard), `Pages/ViewClientService.php`, `src/Filament/Resources/Services/Schemas/CycleInfolist.php`
- Test: `tests/Filament/Services/ClientServiceResourceTest.php`

**Interfaces:**
- Wizard steps: (1) Client — Select searching `ClientDirectory::search()` when bound (value = host key) else package clients; accepts `?host_client=KEY` query param to prefill. (2) Service — template Select or "Custom", name, start/end, frequency, fy end month, referral partner, remarks, dynamic custom fields from template. (3) People — assignee (required) and reviewer from `RoleSettingsService::users()`. (4) Stages — Repeater prefilled from `OnboardingService::preview()` with computed planned dates, editable; due date shown (override input when no rule). Submit → `OnboardingService::create`.
- View page: header with status, client, staff, hours logged; tabs per cycle (stages with planned/original/actual/status/delay, document requests, notes, files with links) and "Change log" tab (manage only). Header actions: Reassign, Add stage, Change due date (reason), Approve closure / Reject closure (visible when closure_requested), Discontinue (reason), Delete (visible only when no activity). All call Task 7–9 services; `DomainException`/`ValidationException` shown as notifications/form errors.
- List filters: client, template, staff, status.

- [ ] **Step 1: Write failing tests** — wizard creates a service via preview data (assert project linked); host_client query prefills; staff cannot open create; approve closure action blocked without deliverable shows error notification; discontinue requires reason; change log tab hidden from staff-with-work-only.
- [ ] **Step 2: Run** `composer test -- --filter=ClientServiceResourceTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add Filament client services resource with onboarding wizard"`

### Task 16: Filament — My Work page and cycle workspace

**Files:**
- Create: `src/Filament/Pages/Services/MyWorkPage.php`, `src/Filament/Pages/Services/CycleWorkspacePage.php` (route param `cycle`), `resources/views/filament/services/my-work.blade.php`, `cycle-workspace.blade.php`. My Work also has a "Reminders" section listing the actor's unread snoozable service notifications with "Snooze 1 day" / "Snooze 2 days" buttons calling `SnoozeService::snooze`.
- Test: `tests/Filament/Services/MyWorkPageTest.php`

**Interfaces:**
- My Work table from `ServiceQueries::myWork`, columns: client, service, period, due date, next stage, red badge (`danger`) when flagged; row click → workspace.
- Workspace actions: update stage (modal: status, actual date, reason/explanation fields `visible` when `DelayEvaluator` says delayed for the entered date), change planned date (reason), add stage, add note (share toggle, filing reference), request documents, receive document (FileUpload + expiry), waive, upload file (kind select), request closure. Access: `ServiceAccess::worksOn`.

- [ ] **Step 1: Write failing tests** — staff sees only own cycles sorted by due date; delayed cycle has flag; stage update with late date and no reason shows validation error; with reason saves; foreign cycle URL → 403; snooze 2 days action works, 3-day option absent.
- [ ] **Step 2: Run** `composer test -- --filter=MyWorkPageTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add My Work page and cycle workspace"`

### Task 17: Filament — Service reports page

**Files:**
- Create: `src/Filament/Pages/Services/ServiceReportsPage.php`, `resources/views/filament/services/reports.blade.php`
- Test: `tests/Filament/Services/ServiceReportsPageTest.php`

**Interfaces:** Dashboard stat cards from `dashboard()`; report Select (6 `ServiceReport` cases) + filters form; paginated table from `rows()`; Excel/PDF actions → `ServiceReportDownload`. Access `canReport`.

- [ ] **Step 1: Write failing tests** — reporter sees dashboard numbers; switching to delay report shows its columns; export action returns download; non-reporter 403.
- [ ] **Step 2: Run** `composer test -- --filter=ServiceReportsPageTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add service reports page"`

### Task 18: Client portal Livewire components

**Files:**
- Create: `src/Portal/MyServices.php`, `src/Portal/ActionNeeded.php`, `src/Portal/NotificationsBell.php`, `src/Portal/NotificationsList.php`; views `resources/views/portal/my-services.blade.php`, `action-needed.blade.php`, `notifications-bell.blade.php`, `notifications-list.blade.php`
- Modify: provider — when `class_exists(\Livewire\Livewire::class)` and `features.client_portal`: register components `timesheet-services.my-services`, `.action-needed`, `.notifications-bell`, `.notifications-list`; `publishes([... 'resources/views/portal' => resource_path('views/vendor/timesheet/portal')], 'timesheet-portal-views')`
- Test: `tests/Feature/Services/PortalComponentsTest.php` (uses `Livewire::test`; add livewire to that test's requirements — it is already a dev dependency)

**Interfaces:**
- Components take no public ids (no client/service id props) — data always derived from `auth()->user()` via `ServiceQueries::portalServices/portalActions`. Read-only: no public write methods except `markRead(string $notificationId)` / `markAllRead()` on notification components, which only touch the actor's own notifications with `data.module = timesheet_services`.
- Bell shows unread count; list paginates 20.
- Views: plain Blade + Tailwind utility classes; stage tracker as a horizontal list of stage chips showing planned vs actual and status colour.

- [ ] **Step 1: Write failing tests** — **Review Focus 5**: contact sees own service and stage tracker; does not see other client's service; internal note text and delay explanation absent from HTML; shared note present; draft link present, working file absent; unauthenticated → empty/403; `markRead` on another user's notification id does nothing; bell count decreases after `markRead`; core boots with Livewire class absent (provider test using a flag to skip registration).
- [ ] **Step 2: Run** `composer test -- --filter=PortalComponentsTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Add read-only client portal components"`

### Task 19: Client import command, docs and release

**Files:**
- Create: `src/Commands/ServicesImportClientsCommand.php` (`timesheet:services:import-clients`)
- Modify: provider (register), `README.md` (Services section: permissions, contracts + binding config, scheduling `timesheet:services:daily` and `timesheet:services:remind` daily at 06:00 org time, portal components + publish tag, notifications table requirement), `docs/PROGRESS.md`, `CHANGELOG.md` (create if missing) entry **v1.4.0**
- Test: `tests/Feature/Services/ImportClientsTest.php`

**Interfaces:** Command iterates `ClientDirectory::all()`, calls `resolve($key, $systemActor)` where actor = `--actor=<user id>` option (required; must have `services_manage`); prints created/updated counts; idempotent.

- [ ] **Step 1: Write failing tests** — fake directory with 3 keys → 3 clients with `host_key` and contacts; rerun → still 3; missing `--actor` → exit 1.
- [ ] **Step 2: Run** `composer test -- --filter=ImportClientsTest` — FAIL.
- [ ] **Step 3: Implement** command and docs.
- [ ] **Step 4: Run** `composer check` (tests + lint + analyse) — Expected: all pass.
- [ ] **Step 5: Commit** `git commit -m "Add client import command and services documentation for v1.4.0"`
- [ ] **Step 6: Ask the user** before merging to `main`, tagging `v1.4.0` and pushing (outward-facing).

---

## Part B — Finhive

### Task 20: Fixed document types

**Files:**
- Create: `app/Enums/DocumentType.php` (string-backed, `label()`): `trade_licence` "Trade Licence", `vat_certificate` "VAT Certificate", `corporate_tax_certificate` "Corporate Tax Certificate", `registration_certificate` "Registration Certificate", `emirates_id` "Emirates ID", `passport` "Passport", `moa` "Memorandum of Association", `other` "Other"
- Create: migration `database/migrations/2026_12_15_000001_normalize_document_types.php` — maps `TL`→`trade_licence`, `Registration Certificate`→`registration_certificate`, `Certificate`→`other`, null/unknown→`other`; `down()` is a no-op (lossy, documented)
- Modify: `app/Models/Document.php` (cast `type` to `DocumentType`), `app/Filament/Resources/DocumentResource.php` (TextInput → `Select::make('type')->options(DocumentType::class)->required()`), any Livewire `DocumentTracker` display of type → `->label()`
- Test: `tests/Feature/DocumentTypeTest.php`

- [ ] **Step 1: Write failing tests** — migration maps the four legacy values; model casts; Filament create form requires a type from the list.
- [ ] **Step 2: Run** `php -d memory_limit=512M artisan test --filter=DocumentTypeTest` — FAIL.
- [ ] **Step 3: Implement.** Confirm the final type list with the user before running the migration on real data.
- [ ] **Step 4: Run** — PASS; `php vendor/bin/pint --dirty`.
- [ ] **Step 5: Commit** `git commit -m "Use a fixed document type list"`

### Task 21: Adapters, bindings and permissions

**Files:**
- Create: `app/Timesheet/FinhiveClientDirectory.php`, `app/Timesheet/FinhiveDocumentStore.php`, `app/Timesheet/FinhiveDeliverablePublisher.php`, `database/seeders/TimesheetServicesPermissionSeeder.php`
- Modify: `composer.json` (constraint `^1.4.0`; during development a `path` repository to `E:/packages/laravel-timesheet` placed **before** the vcs entry, removed before merge), `config/timesheet.php` (new keys from package Task 1; bindings to the three classes; `timezone` → `Asia/Dubai` only if the user confirms), `routes/console.php` (schedule `timesheet:services:daily` 05:30 and `timesheet:services:remind` 06:00; remove `notifications:document-reminders` from `schedule:notifications` since package sends 30/7 client expiry reminders)
- Test: `tests/Feature/Timesheet/AdaptersTest.php`

**Interfaces:**
- `FinhiveClientDirectory`: `search()` over `User::role('client')` by `company_name`/`name`/`email` → `[user_id => company_name ?: name]`; `all()` yields client user ids; `resolve($userId, $actor)` → `Client` by `host_key = (string) $userId`, name `company_name ?: name`, code `FH-{userId}`, then `MasterDataService::setClientContact`-equivalent upsert (use package service API; actor must have services_manage).
- `FinhiveDocumentStore`: `types()` → `DocumentType` options except `other`; `forClient($client)` → contact user's `Document` rows mapped to `ClientDocumentData` (url `route('documents.view', $doc)`); `store()` creates `Document` for contact with `expiry_date`, file on the disk `Document` already uses.
- `FinhiveDeliverablePublisher`: `publish()` creates `FileUpload` (title = label, visibility private, uploaded_by actor) and, when visible, attaches contact user with `can_download = true` (so it appears in `/files`); reference = `FileUpload` id; `url()` → `route('file.view', $id)`.
- Seeder creates `timesheet.services.manage|work|reports` on guard `web` and grants: admin role all three; staff role `work` (role names from existing seeders — check `RoleSeeder`).

- [ ] **Step 1: Write failing tests** — directory search finds a client user by company; resolve is idempotent and links contact; document store returns contact's documents with expiry; store creates `Document`; publisher creates `FileUpload` visible to contact via `FileUpload::forUser` scope only when visible; seeder grants permissions.
- [ ] **Step 2: Run** `php -d memory_limit=512M artisan test --filter=AdaptersTest` — FAIL.
- [ ] **Step 3: Implement**; `composer update mebron/laravel-timesheet`; `php artisan migrate`; `php artisan filament:assets`.
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `git commit -m "Connect Finhive to timesheet client services"`

### Task 22: Portal page, bell and client screen action

**Files:**
- Create: `app/Livewire/ServicesPage.php` + `resources/views/livewire/services-page.blade.php` (layout matching `FileViewer`, embeds `<livewire:timesheet-services.my-services />` and `<livewire:timesheet-services.action-needed />`), `resources/views/livewire/service-notifications-page.blade.php` route for the list
- Modify: `routes/web.php` (in the auth group: `Route::get('/my-services', ServicesPage::class)->name('my-services')` — `/services` is taken by the marketing page; `/my-services/notifications`), portal sidebar/nav partial (add "Services" link) and header (add `<livewire:timesheet-services.notifications-bell />`), publish portal views and restyle with Flux components, client Users Filament resource table/view (add "Add service" action → `ClientServiceResource::getUrl('create', ['host_client' => $record->id])`, visible with `timesheet.services.manage`)
- Test: `tests/Feature/Timesheet/PortalPageTest.php`

- [ ] **Step 1: Write failing tests** — client user GET `/my-services` → 200 showing own service name; other client's service name absent; guest redirected to login; header renders bell for client users; "Add service" action URL contains `host_client`.
- [ ] **Step 2: Run** `php -d memory_limit=512M artisan test --filter=PortalPageTest` — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** full suite `php -d memory_limit=512M artisan test` — PASS; `php vendor/bin/pint --dirty`.
- [ ] **Step 5: Commit** `git commit -m "Add client services portal page and admin entry point"`
- [ ] **Step 6:** Run `php artisan timesheet:services:import-clients --actor=<admin id>` locally and spot-check in the browser (admin wizard, My Work, portal). Ask the user before merging to `master` and pushing.
