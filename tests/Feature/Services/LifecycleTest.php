<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DeliverableKind;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Events\Services\ClosureRequested;
use Mebron\Timesheet\Events\Services\ServiceAssigned;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleDeliverable;
use Mebron\Timesheet\Models\Services\CycleNote;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\ClientServices\LifecycleService;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

function withLifecycleFixture(Closure $test, Frequency $frequency = Frequency::Quarterly): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-07-15 09:00:00', 'UTC')));
        $manager = $fixture->employee();
        $staff = $fixture->employee();
        $reviewer = $fixture->employee();
        $other = $fixture->employee();
        Gate::define('timesheet.services.manage', fn ($actor) => $actor->is($manager));
        Gate::define('timesheet.services.work', fn ($actor) => $actor->is($staff) || $actor->is($reviewer) || $actor->is($other));
        $service = ClientService::factory()->create([
            'assigned_user_id' => $staff->getKey(),
            'reviewer_user_id' => $reviewer->getKey(),
            'frequency' => $frequency,
        ]);
        $project = Project::query()->findOrFail($service->getAttribute('project_id'));
        $task = new Task;
        $task->forceFill(['name' => 'Service work', 'code' => 'WORK', 'project_id' => $project->getKey()])->save();
        $members = [$staff->getKey(), $reviewer->getKey()];
        $project->users()->sync($members);
        $task->users()->sync($members);
        $cycle = ServiceCycle::factory()->create([
            'client_service_id' => $service->getKey(),
            'due_date' => '2026-07-28',
            'original_due_date' => '2026-07-28',
        ]);
        $filing = CycleStage::factory()->create([
            'cycle_id' => $cycle->getKey(), 'name' => 'Filed', 'position' => 0, 'is_filing' => true,
            'planned_date' => '2026-07-26', 'original_planned_date' => '2026-07-26',
        ]);
        $test($manager, $staff, $reviewer, $other, $service, $cycle, $filing, $project, $task);
    } finally {
        $fixture->down();
    }
}

function lifecycleDeliverable(ServiceCycle $cycle, DeliverableKind $kind, int|string $uploader): void
{
    (new CycleDeliverable)->forceFill([
        'cycle_id' => $cycle->getKey(), 'kind' => $kind, 'label' => 'File', 'host_reference' => 'ref',
        'uploaded_by' => $uploader, 'created_at' => now('UTC'),
    ])->save();
}

function lifecycleEntry(int|string $user, Task $task): void
{
    (new TimeEntry)->forceFill([
        'user_id' => $user, 'task_id' => $task->getKey(), 'work_date' => '2026-07-10', 'duration_seconds' => 3600,
        'activity_note' => 'Work', 'entry_type' => 'manual', 'status' => 'draft',
    ])->save();
}

function readyToClose(ServiceCycle $cycle, CycleStage $filing, int|string $uploader): void
{
    $filing->forceFill(['actual_date' => '2026-07-14'])->save();
    lifecycleDeliverable($cycle, DeliverableKind::Deliverable, $uploader);
}

it('requests closure from an open cycle and dispatches the event', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle): void {
        Event::fake([ClosureRequested::class]);
        app(LifecycleService::class)->requestClosure($staff, (int) $cycle->getKey());

        $cycle->refresh();
        expect($cycle->getAttribute('status'))->toBe(CycleStatus::ClosureRequested)
            ->and((string) $cycle->getAttribute('closure_requested_by'))->toBe((string) $staff->getKey())
            ->and($cycle->getAttribute('closure_requested_at'))->not->toBeNull();
        Event::assertDispatched(ClosureRequested::class, fn ($e) => $e->cycleId === (int) $cycle->getKey());
        expect(fn () => app(LifecycleService::class)->requestClosure($staff, (int) $cycle->getKey()))
            ->toThrow(DomainException::class, 'cycle_not_open');
    });
});

it('rejects closure requests from unrelated users', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle): void {
        expect(fn () => app(LifecycleService::class)->requestClosure($other, (int) $cycle->getKey()))
            ->toThrow(AuthorizationException::class);
    });
});

it('refuses approval without a filing date', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle): void {
        lifecycleDeliverable($cycle, DeliverableKind::Deliverable, $staff->getKey());
        app(LifecycleService::class)->requestClosure($staff, (int) $cycle->getKey());

        expect(fn () => app(LifecycleService::class)->approveClosure($manager, (int) $cycle->getKey()))
            ->toThrow(DomainException::class, 'closure_requirements');
    });
});

it('refuses approval when only a draft was uploaded', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle, $filing): void {
        $filing->forceFill(['actual_date' => '2026-07-14'])->save();
        lifecycleDeliverable($cycle, DeliverableKind::Draft, $staff->getKey());
        app(LifecycleService::class)->requestClosure($staff, (int) $cycle->getKey());

        expect(fn () => app(LifecycleService::class)->approveClosure($manager, (int) $cycle->getKey()))
            ->toThrow(DomainException::class, 'closure_requirements');
    });
});

it('approves closure with a filing date and deliverable', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle, $filing): void {
        readyToClose($cycle, $filing, $staff->getKey());
        app(LifecycleService::class)->requestClosure($staff, (int) $cycle->getKey());
        app(LifecycleService::class)->approveClosure($manager, (int) $cycle->getKey());

        $cycle->refresh();
        expect($cycle->getAttribute('status'))->toBe(CycleStatus::Closed)
            ->and((string) $cycle->getAttribute('closed_by'))->toBe((string) $manager->getKey())
            ->and($cycle->getAttribute('closed_at'))->not->toBeNull()
            ->and($service->refresh()->getAttribute('status'))->toBe(ServiceStatus::Active)
            ->and(AuditEvent::query()->where('subject_type', 'ServiceCycle')->where('event', 'closed')->exists())->toBeTrue();
    });
});

it('completes a one-off service when its cycle is approved', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle, $filing): void {
        readyToClose($cycle, $filing, $staff->getKey());
        app(LifecycleService::class)->requestClosure($staff, (int) $cycle->getKey());
        app(LifecycleService::class)->approveClosure($manager, (int) $cycle->getKey());

        expect($service->refresh()->getAttribute('status'))->toBe(ServiceStatus::Completed);
    }, Frequency::OneOff);
});

it('stops staff approving closure and requires the closure_requested state', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle, $filing): void {
        readyToClose($cycle, $filing, $staff->getKey());

        expect(fn () => app(LifecycleService::class)->approveClosure($manager, (int) $cycle->getKey()))
            ->toThrow(DomainException::class, 'cycle_not_closure_requested');

        app(LifecycleService::class)->requestClosure($staff, (int) $cycle->getKey());

        expect(fn () => app(LifecycleService::class)->approveClosure($staff, (int) $cycle->getKey()))
            ->toThrow(AuthorizationException::class)
            ->and(fn () => app(LifecycleService::class)->rejectClosure($staff, (int) $cycle->getKey(), 'Not ready yet'))
            ->toThrow(AuthorizationException::class);
    });
});

it('rejects closure back to open with an internal note', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle): void {
        app(LifecycleService::class)->requestClosure($staff, (int) $cycle->getKey());
        app(LifecycleService::class)->rejectClosure($manager, (int) $cycle->getKey(), 'Missing the signed return');

        $cycle->refresh();
        $note = CycleNote::query()->where('cycle_id', $cycle->getKey())->sole();
        expect($cycle->getAttribute('status'))->toBe(CycleStatus::Open)
            ->and($cycle->getAttribute('closure_requested_by'))->toBeNull()
            ->and($note->getAttribute('body'))->toContain('Missing the signed return')
            ->and((bool) $note->getAttribute('share_with_client'))->toBeFalse()
            ->and(fn () => app(LifecycleService::class)->rejectClosure($manager, (int) $cycle->getKey(), 'Again again'))
            ->toThrow(DomainException::class, 'cycle_not_closure_requested');
    });
});

it('requires a reason to reject closure', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle): void {
        app(LifecycleService::class)->requestClosure($staff, (int) $cycle->getKey());

        expect(fn () => app(LifecycleService::class)->rejectClosure($manager, (int) $cycle->getKey(), ' a '))
            ->toThrow(ValidationException::class);
    });
});

it('reassigns membership without touching the old assignee time entries', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle, $filing, $project, $task): void {
        lifecycleEntry($staff->getKey(), $task);
        Event::fake([ServiceAssigned::class]);

        app(LifecycleService::class)->reassign($manager, (int) $service->getKey(), (int) $other->getKey(), (int) $reviewer->getKey());

        $ids = fn ($relation) => $relation->pluck('employee_number')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $expected = [(int) $reviewer->getKey(), (int) $other->getKey()];
        sort($expected);
        $service->refresh();

        expect((string) $service->getAttribute('assigned_user_id'))->toBe((string) $other->getKey())
            ->and($ids($project->users()))->toBe($expected)
            ->and($ids($task->users()))->toBe($expected)
            ->and(TimeEntry::query()->where('user_id', $staff->getKey())->count())->toBe(1);
        Event::assertDispatched(ServiceAssigned::class, fn ($e) => (string) $e->assigneeId === (string) $other->getKey());
        $audit = AuditEvent::query()->where('subject_type', 'ClientService')->where('event', 'reassigned')->sole();
        expect((string) $audit->metadata['previous_assigned_user_id'])->toBe((string) $staff->getKey());
    });
});

it('keeps a removed assignee who becomes the reviewer as a member', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle, $filing, $project): void {
        app(LifecycleService::class)->reassign($manager, (int) $service->getKey(), (int) $other->getKey(), (int) $staff->getKey());

        expect($project->users()->whereKey($staff->getKey())->exists())->toBeTrue()
            ->and($project->users()->whereKey($reviewer->getKey())->exists())->toBeFalse();
    });
});

it('guards reassignment inputs', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service): void {
        $lifecycle = app(LifecycleService::class);

        expect(fn () => $lifecycle->reassign($manager, (int) $service->getKey(), (int) $staff->getKey(), (int) $reviewer->getKey()))
            ->toThrow(DomainException::class, 'same_assignee')
            ->and(fn () => $lifecycle->reassign($manager, (int) $service->getKey(), (int) $other->getKey(), (int) $other->getKey()))
            ->toThrow(ValidationException::class)
            ->and(fn () => $lifecycle->reassign($manager, (int) $service->getKey(), 999999, null))
            ->toThrow(ValidationException::class)
            ->and(fn () => $lifecycle->reassign($staff, (int) $service->getKey(), (int) $other->getKey(), null))
            ->toThrow(AuthorizationException::class);
    });
});

it('changes only the reviewer when the assignee is unchanged', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle, $filing, $project): void {
        Event::fake([ServiceAssigned::class]);

        app(LifecycleService::class)->reassign($manager, (int) $service->getKey(), (int) $staff->getKey(), (int) $other->getKey());

        $service->refresh();
        expect((string) $service->getAttribute('assigned_user_id'))->toBe((string) $staff->getKey())
            ->and((string) $service->getAttribute('reviewer_user_id'))->toBe((string) $other->getKey())
            ->and($project->users()->whereKey($other->getKey())->exists())->toBeTrue()
            ->and($project->users()->whereKey($reviewer->getKey())->exists())->toBeFalse()
            ->and(AuditEvent::query()->where('subject_type', 'ClientService')->where('event', 'reassigned')->count())->toBe(1);
        Event::assertNotDispatched(ServiceAssigned::class);

        app(LifecycleService::class)->reassign($manager, (int) $service->getKey(), (int) $staff->getKey(), null);
        expect($service->refresh()->getAttribute('reviewer_user_id'))->toBeNull();
    });
});

it('allows clearing the reviewer on reassignment', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle, $filing, $project): void {
        app(LifecycleService::class)->reassign($manager, (int) $service->getKey(), (int) $other->getKey(), null);

        expect($service->refresh()->getAttribute('reviewer_user_id'))->toBeNull()
            ->and($project->users()->count())->toBe(1);
    });
});

it('discontinues a service, closing cycles and archiving the project', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle, $filing, $project): void {
        expect(fn () => app(LifecycleService::class)->discontinue($manager, (int) $service->getKey(), 'x'))
            ->toThrow(ValidationException::class)
            ->and(fn () => app(LifecycleService::class)->discontinue($staff, (int) $service->getKey(), 'Client left'))
            ->toThrow(AuthorizationException::class);

        app(LifecycleService::class)->discontinue($manager, (int) $service->getKey(), 'Client left');

        $service->refresh();
        expect($service->getAttribute('status'))->toBe(ServiceStatus::Discontinued)
            ->and($service->getAttribute('discontinued_reason'))->toBe('Client left')
            ->and($service->getAttribute('discontinued_at'))->not->toBeNull()
            ->and($cycle->refresh()->getAttribute('status'))->toBe(CycleStatus::Closed)
            ->and(CycleNote::query()->where('cycle_id', $cycle->getKey())->sole()->getAttribute('body'))->toBe('Discontinued: Client left')
            ->and($project->refresh()->getAttribute('archived_at'))->not->toBeNull()
            ->and(fn () => app(LifecycleService::class)->discontinue($manager, (int) $service->getKey(), 'Client left'))
            ->toThrow(DomainException::class, 'service_not_active');
    });
});

it('blocks deletion when the service has a note', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle): void {
        (new CycleNote)->forceFill([
            'cycle_id' => $cycle->getKey(), 'author_id' => $staff->getKey(), 'body' => 'Hi', 'created_at' => now('UTC'),
        ])->save();

        expect(fn () => app(LifecycleService::class)->delete($manager, (int) $service->getKey()))
            ->toThrow(DomainException::class, 'service_has_activity')
            ->and(ClientService::query()->count())->toBe(1);
    });
});

it('blocks deletion when time was logged or a stage was done', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle, $filing, $project, $task): void {
        $filing->forceFill(['actual_date' => '2026-07-14'])->save();
        expect(fn () => app(LifecycleService::class)->delete($manager, (int) $service->getKey()))
            ->toThrow(DomainException::class, 'service_has_activity');

        $filing->forceFill(['actual_date' => null])->save();
        lifecycleEntry($staff->getKey(), $task);
        expect(fn () => app(LifecycleService::class)->delete($manager, (int) $service->getKey()))
            ->toThrow(DomainException::class, 'service_has_activity');
    });
});

it('deletes an untouched service with its cycles, project and task', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle, $filing, $project, $task): void {
        expect(fn () => app(LifecycleService::class)->delete($staff, (int) $service->getKey()))
            ->toThrow(AuthorizationException::class);

        app(LifecycleService::class)->delete($manager, (int) $service->getKey());

        expect(ClientService::query()->count())->toBe(0)
            ->and(ServiceCycle::query()->count())->toBe(0)
            ->and(CycleStage::query()->count())->toBe(0)
            ->and(Project::query()->whereKey($project->getKey())->exists())->toBeFalse()
            ->and(Task::query()->whereKey($task->getKey())->exists())->toBeFalse()
            ->and(DB::table('timesheet_project_user')->count())->toBe(0)
            ->and(AuditEvent::query()->where('subject_type', 'ClientService')->where('event', 'deleted')->exists())->toBeTrue();
    });
});

it('blocks deletion when a document was received', function (): void {
    withLifecycleFixture(function ($manager, $staff, $reviewer, $other, $service, $cycle): void {
        DB::table('timesheet_document_requests')->insert([
            'cycle_id' => $cycle->getKey(), 'document_type' => 'other', 'label' => 'Licence',
            'status' => 'received', 'requested_at' => now('UTC'), 'received_at' => now('UTC'),
        ]);

        expect(fn () => app(LifecycleService::class)->delete($manager, (int) $service->getKey()))
            ->toThrow(DomainException::class, 'service_has_activity');
    });
});
