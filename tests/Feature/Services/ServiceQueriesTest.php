<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Data\Services\ClientDocumentData;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DeliverableKind;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleDeliverable;
use Mebron\Timesheet\Models\Services\CycleNote;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Models\TimerSession;
use Mebron\Timesheet\Services\AuditLog;
use Mebron\Timesheet\Services\ClientServices\ServiceQueries;
use Mebron\Timesheet\Support\HostUser;
use Mebron\Timesheet\Tests\RecordsFixture;

final class QueriesFakeStore implements DocumentStore
{
    /** @var list<ClientDocumentData> */
    public array $docs = [];

    public function types(): array
    {
        return ['pan' => 'PAN'];
    }

    public function forClient(Client $client): array
    {
        return $this->docs;
    }

    public function store(Client $client, string $type, UploadedFile $file, ?CarbonImmutable $expiresOn, Authenticatable $actor): string
    {
        return 'x';
    }
}

final class QueriesFakePublisher implements DeliverablePublisher
{
    public function publish(Client $client, UploadedFile $file, string $label, bool $visibleToClient, Authenticatable $actor): string
    {
        return 'x';
    }

    public function url(string $reference): ?string
    {
        return 'https://files.test/'.$reference;
    }
}

function withQueriesFixture(Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $store = new QueriesFakeStore;
        app()->instance(DocumentStore::class, $store);
        app()->instance(DeliverablePublisher::class, new QueriesFakePublisher);
        $manager = $fixture->employee();
        $staff = $fixture->employee();
        $reviewer = $fixture->employee();
        $stranger = $fixture->employee();
        Gate::define('timesheet.services.manage', fn ($actor) => $actor->is($manager));
        Gate::define('timesheet.services.work', fn ($actor) => $actor->is($staff) || $actor->is($reviewer) || $actor->is($stranger));
        $test($fixture, $manager, $staff, $reviewer, $stranger, $store);
    } finally {
        $fixture->down();
    }
}

function makeService(object $staff, ?object $reviewer = null, ?Client $client = null): ClientService
{
    return ClientService::factory()->create(array_filter([
        'assigned_user_id' => $staff->getKey(),
        'reviewer_user_id' => $reviewer?->getKey(),
        'client_id' => $client?->getKey(),
        'name' => 'GST filing',
    ]));
}

function makeCycle(ClientService $service, array $attributes = []): ServiceCycle
{
    static $n = 0;
    $n++;

    return ServiceCycle::factory()->create(array_merge([
        'client_service_id' => $service->getKey(),
        'period_start' => CarbonImmutable::parse('2020-01-01', 'UTC')->addMonths($n)->toDateString(),
    ], $attributes));
}

function makeContact(Client $client, object $user): void
{
    DB::table('timesheet_client_contacts')->insert(['client_id' => $client->getKey(), 'user_id' => $user->getKey()]);
}

it('lists my work ordered by due date with flags and excludes closed and unrelated cycles', function (): void {
    withQueriesFixture(function ($fixture, $manager, $staff, $reviewer, $stranger): void {
        $service = makeService($staff, $reviewer);
        $late = makeCycle($service, ['due_date' => '2026-07-20']);
        $soon = makeCycle($service, ['due_date' => '2026-07-10', 'status' => CycleStatus::ClosureRequested]);
        $future = makeCycle($service, ['due_date' => '2026-09-01']);
        makeCycle($service, ['due_date' => '2026-07-01', 'status' => CycleStatus::Closed]);
        CycleStage::factory()->create(['cycle_id' => $future->getKey(), 'planned_date' => '2026-07-05', 'status' => StageStatus::Pending]);
        $otherService = makeService($manager);
        makeCycle($otherService);
        $today = CarbonImmutable::parse('2026-07-15', 'UTC');
        $queries = app(ServiceQueries::class);

        $mine = $queries->myWork($staff);

        expect($mine->pluck('id')->all())->toBe([$soon->getKey(), $late->getKey(), $future->getKey()])
            ->and($mine[0]->isFlagged($today))->toBeTrue()
            ->and($mine[1]->isFlagged($today))->toBeFalse()
            ->and($mine[2]->isFlagged($today))->toBeTrue()
            ->and($mine[0]->relationLoaded('service'))->toBeTrue()
            ->and($mine[0]->service->relationLoaded('client'))->toBeTrue()
            ->and($mine[0]->relationLoaded('stages'))->toBeTrue()
            ->and($queries->myWork($reviewer))->toHaveCount(3)
            ->and($queries->myWork($stranger))->toHaveCount(0);
    });
});

it('flags a cycle with a delayed stage even when not yet due', function (): void {
    withQueriesFixture(function ($fixture, $manager, $staff): void {
        $service = makeService($staff);
        $cycle = makeCycle($service, ['due_date' => '2026-12-01']);
        CycleStage::factory()->create(['cycle_id' => $cycle->getKey(), 'status' => StageStatus::Delayed]);

        $cycle = app(ServiceQueries::class)->myWork($staff)->first();

        expect($cycle->isFlagged(CarbonImmutable::parse('2026-07-15', 'UTC')))->toBeTrue();
    });
});

it('filters services for managers', function (): void {
    withQueriesFixture(function ($fixture, $manager, $staff, $reviewer): void {
        $a = makeService($staff);
        $b = makeService($reviewer);
        $b->forceFill(['status' => ServiceStatus::Completed])->save();
        $queries = app(ServiceQueries::class);

        expect($queries->forManager($manager, [])->count())->toBe(2)
            ->and($queries->forManager($manager, ['assigned_user_id' => $staff->getKey()])->pluck('id')->all())->toBe([$a->getKey()])
            ->and($queries->forManager($manager, ['status' => 'completed'])->pluck('id')->all())->toBe([$b->getKey()])
            ->and($queries->forManager($manager, ['client_id' => $a->client_id])->pluck('id')->all())->toBe([$a->getKey()])
            ->and(fn () => $queries->forManager($staff, []))->toThrow(AuthorizationException::class);
    });
});

it('returns the change log to managers only and covers child records', function (): void {
    withQueriesFixture(function ($fixture, $manager, $staff): void {
        $service = makeService($staff);
        $cycle = makeCycle($service);
        $stage = CycleStage::factory()->create(['cycle_id' => $cycle->getKey()]);
        $note = (new CycleNote)->forceFill(['cycle_id' => $cycle->getKey(), 'author_id' => $staff->getKey(), 'body' => 'n', 'share_with_client' => false, 'created_at' => now()]);
        $note->save();
        $other = makeService($manager);
        $audit = app(AuditLog::class);
        $audit->record($manager, $service, 'created');
        $audit->record($manager, $cycle, 'closed');
        $audit->record($manager, $stage, 'updated');
        $audit->record($manager, $note, 'created');
        $audit->record($manager, $other, 'created');
        $queries = app(ServiceQueries::class);

        $log = $queries->changeLog($manager, $service);

        expect($log)->toHaveCount(4)
            ->and($log->pluck('subject_type')->sort()->values()->all())->toBe(['ClientService', 'CycleNote', 'CycleStage', 'ServiceCycle'])
            ->and(fn () => $queries->changeLog($staff, $service))->toThrow(AuthorizationException::class);
    });
});

it('sums hours on the project and ignores running timers', function (): void {
    withQueriesFixture(function ($fixture, $manager, $staff): void {
        $service = makeService($staff);
        $task = new Task;
        $task->forceFill(['name' => 'T', 'code' => 'T1']);
        $service->project->tasks()->save($task);
        foreach ([3600, 1800] as $seconds) {
            (new TimeEntry)->forceFill([
                'user_id' => $staff->getKey(), 'task_id' => $task->getKey(), 'work_date' => '2026-07-01',
                'duration_seconds' => $seconds, 'activity_note' => 'x', 'entry_type' => 'manual', 'status' => EntryStatus::Approved,
            ])->save();
        }
        (new TimerSession)->forceFill([
            'user_id' => $staff->getKey(), 'task_id' => $task->getKey(), 'started_at' => now('UTC')->subHour(),
            'state' => 'running', 'operation_id' => (string) Str::uuid(),
        ])->save();
        $unrelated = $fixture->task('OTHER');
        (new TimeEntry)->forceFill([
            'user_id' => $staff->getKey(), 'task_id' => $unrelated->getKey(), 'work_date' => '2026-07-01',
            'duration_seconds' => 999, 'activity_note' => 'x', 'entry_type' => 'manual', 'status' => EntryStatus::Approved,
        ])->save();

        expect(app(ServiceQueries::class)->hoursLogged($service))->toBe(5400);
    });
});

it('builds a portal view that hides internal data', function (): void {
    withQueriesFixture(function ($fixture, $manager, $staff, $reviewer, $stranger): void {
        $contact = $fixture->employee();
        $service = makeService($staff);
        makeContact($service->client, $contact);
        $cycle = makeCycle($service, ['due_date' => '2026-08-01']);
        makeCycle($service, ['due_date' => '2026-07-01', 'status' => CycleStatus::Closed]);
        CycleStage::factory()->create([
            'cycle_id' => $cycle->getKey(), 'name' => 'Prepare', 'planned_date' => '2026-07-10', 'actual_date' => '2026-07-12',
            'status' => StageStatus::Delayed, 'delay_reason' => 'client_delay', 'delay_explanation' => 'SECRET-EXPLANATION',
        ]);
        foreach ([['Public note', true], ['SECRET-INTERNAL', false]] as [$body, $share]) {
            (new CycleNote)->forceFill(['cycle_id' => $cycle->getKey(), 'author_id' => $staff->getKey(), 'body' => $body, 'share_with_client' => $share, 'created_at' => now()])->save();
        }
        foreach ([[DeliverableKind::Draft, 'Draft v1', 'ref-draft'], [DeliverableKind::WorkingFile, 'SECRET-WORKING', 'ref-work'], [DeliverableKind::Deliverable, 'Final', 'ref-final']] as [$kind, $label, $ref]) {
            (new CycleDeliverable)->forceFill(['cycle_id' => $cycle->getKey(), 'kind' => $kind, 'label' => $label, 'host_reference' => $ref, 'uploaded_by' => $staff->getKey(), 'created_at' => now()])->save();
        }
        app(AuditLog::class)->record($staff, $cycle, 'closed', 'SECRET-AUDIT');

        $views = app(ServiceQueries::class)->portalServices($contact);

        expect($views)->toHaveCount(1)
            ->and($views[0]->name)->toBe('GST filing')
            ->and($views[0]->contactLabel)->toBe(HostUser::label($staff))
            ->and($views[0]->nextDueDate?->toDateString())->toBe('2026-08-01');

        $json = json_encode($views, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        expect($json)->toContain('Public note', 'Draft v1', 'Final', 'https://files.test/ref-draft', 'Prepare')
            ->and($json)->not->toContain('SECRET')
            ->and($json)->not->toContain('client_delay')
            ->and($json)->not->toContain('ref-work');
        expect(app(ServiceQueries::class)->portalServices($stranger))->toBe([]);
    });
});

it('gives a contact nothing for another client', function (): void {
    withQueriesFixture(function ($fixture, $manager, $staff): void {
        $contactA = $fixture->employee();
        $contactB = $fixture->employee();
        $a = makeService($staff);
        $b = makeService($staff);
        makeContact($a->client, $contactA);
        makeContact($b->client, $contactB);
        foreach ([$a, $b] as $s) {
            $cycle = makeCycle($s);
            DocumentRequest::query()->forceCreate(['cycle_id' => $cycle->getKey(), 'document_type' => 'pan', 'label' => 'PAN '.$s->getKey(), 'status' => 'requested', 'requested_at' => now('UTC')]);
        }
        $queries = app(ServiceQueries::class);
        $today = CarbonImmutable::parse('2026-07-15', 'UTC');

        $viewsA = $queries->portalServices($contactA);
        $actionsA = $queries->portalActions($contactA, $today);

        expect($viewsA)->toHaveCount(1)
            ->and($viewsA[0]->name)->toBe('GST filing')
            ->and($actionsA)->toHaveCount(1)
            ->and($actionsA[0]->label)->toContain('PAN '.$a->getKey())
            ->and(json_encode($actionsA))->not->toContain('PAN '.$b->getKey());
    });
});

it('lists portal actions for requests, pending approvals and expiring documents', function (): void {
    withQueriesFixture(function ($fixture, $manager, $staff, $reviewer, $stranger, $store): void {
        $contact = $fixture->employee();
        $service = makeService($staff);
        makeContact($service->client, $contact);
        $cycle = makeCycle($service, ['due_date' => '2026-08-01']);
        DocumentRequest::query()->forceCreate(['cycle_id' => $cycle->getKey(), 'document_type' => 'pan', 'label' => 'PAN', 'status' => 'requested', 'is_renewal' => true, 'requested_at' => now('UTC')]);
        DocumentRequest::query()->forceCreate(['cycle_id' => $cycle->getKey(), 'document_type' => 'pan', 'label' => 'Received one', 'status' => 'received', 'requested_at' => now('UTC')]);
        CycleStage::factory()->create(['cycle_id' => $cycle->getKey(), 'awaits_client' => AwaitsClient::Approval, 'planned_date' => '2026-07-25', 'status' => StageStatus::Pending]);
        foreach (['ref-old', 'ref-new'] as $ref) {
            (new CycleDeliverable)->forceFill(['cycle_id' => $cycle->getKey(), 'kind' => DeliverableKind::Draft, 'label' => $ref, 'host_reference' => $ref, 'uploaded_by' => $staff->getKey(), 'created_at' => now()])->save();
        }
        $store->docs = [
            new ClientDocumentData('d1', 'pan', 'PAN card', CarbonImmutable::parse('2026-07-30', 'UTC'), null),
            new ClientDocumentData('d2', 'gst', 'GST cert', CarbonImmutable::parse('2027-07-30', 'UTC'), null),
        ];

        $actions = app(ServiceQueries::class)->portalActions($contact, CarbonImmutable::parse('2026-07-15', 'UTC'));
        $byKind = collect($actions)->groupBy('kind');

        expect($actions)->toHaveCount(3)
            ->and($byKind['documents_requested'][0]->label)->toContain('PAN')->toContain('update')
            ->and($byKind['documents_requested'][0]->dueDate?->toDateString())->toBe('2026-08-01')
            ->and($byKind['documents_requested'][0]->serviceName)->toBe('GST filing')
            ->and($byKind['approval_pending'][0]->label)->toContain('draft')->toContain('ref-new')
            ->and($byKind['approval_pending'][0]->dueDate?->toDateString())->toBe('2026-07-25')
            ->and($byKind['document_expiring'][0]->label)->toContain('PAN card')
            ->and($byKind['document_expiring'][0]->dueDate?->toDateString())->toBe('2026-07-30');
    });
});
