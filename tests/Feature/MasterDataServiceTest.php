<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Enums\TimerState;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Models\TimerSession;
use Mebron\Timesheet\Services\MasterDataService;
use Mebron\Timesheet\Tests\RecordsFixture;

it('scopes assignment changes, archives records and preserves an active or historical hierarchy', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $manager = $fixture->employee();
        $member = $fixture->employee();
        Gate::define('timesheet.manage', fn ($actor) => $actor->is($manager));
        $service = app(MasterDataService::class);

        $client = Client::factory()->create();
        $destination = Client::factory()->create();
        $project = Project::factory()->for($client)->create();
        $other = Project::factory()->for($destination, 'client')->create();
        $task = Task::factory()->for($project)->create();

        expect(fn () => $service->archive($member, $task))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->setTaskMembers($manager, $other->getKey(), $task->getKey(), []))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $service->setTaskMembers($manager, $project->getKey(), $task->getKey(), [$member->getKey()]))->toThrow(DomainException::class);

        $service->setProjectMembers($manager, $project->getKey(), [$member->getKey()]);
        $service->setTaskMembers($manager, $project->getKey(), $task->getKey(), [$member->getKey()]);
        expect($task->users()->whereKey($member->getKey())->exists())->toBeTrue()
            ->and(fn () => $service->saveTask($manager, $task->getKey(), $other->getKey(), 'Move', 'MOVE'))->toThrow(DomainException::class);

        $service->setProjectMembers($manager, $project->getKey(), []);
        expect($task->users()->exists())->toBeFalse();

        $timer = new TimerSession;
        $timer->forceFill([
            'user_id' => $member->getKey(),
            'task_id' => $task->getKey(),
            'operation_id' => Str::uuid(),
            'state' => TimerState::Running,
            'started_at' => now('UTC'),
        ])->save();

        expect(fn () => $service->saveTask($manager, $task->getKey(), $other->getKey(), 'Move', 'MOVE'))->toThrow(DomainException::class)
            ->and(fn () => $service->saveProject($manager, $project->getKey(), $destination->getKey(), 'Move', 'MOVE'))->toThrow(DomainException::class);
        $timer->delete();

        (new TimeEntry)->forceFill([
            'user_id' => $member->getKey(),
            'task_id' => $task->getKey(),
            'work_date' => '2026-01-01',
            'duration_seconds' => 60,
            'activity_note' => 'Synthetic note',
            'entry_type' => EntryType::Manual,
            'status' => EntryStatus::Draft,
        ])->save();

        expect(fn () => $service->saveTask($manager, $task->getKey(), $other->getKey(), 'Move', 'MOVE'))->toThrow(DomainException::class)
            ->and(fn () => $service->saveProject($manager, $project->getKey(), $destination->getKey(), 'Move', 'MOVE'))->toThrow(DomainException::class);

        $service->archive($manager, $task);
        $service->archive($manager, $task);
        expect($task->fresh()->getAttribute('archived_at'))->not->toBeNull()
            ->and(TimeEntry::query()->count())->toBe(1)
            ->and(AuditEvent::query()->where('event', 'archived')->count())->toBe(1)
            ->and(AuditEvent::query()->where('event', 'members_updated')->count())->toBe(3);
    } finally {
        $fixture->down();
    }
})->group('database');
