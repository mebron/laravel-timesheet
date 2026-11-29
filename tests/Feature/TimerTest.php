<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\TimerState;
use Mebron\Timesheet\Events\TimerStarted;
use Mebron\Timesheet\Events\TimerStopped;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\TimeEntryService;
use Mebron\Timesheet\Services\TimerService;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

it('starts a single authorized timer and restores it from persistent state', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $actor = $fixture->employee();
        $other = $fixture->employee();
        $task = $fixture->task();
        $task->project()->firstOrFail()->users()->attach($actor);
        $task->users()->attach($actor);
        $start = CarbonImmutable::parse('2026-01-01 08:00:10', 'UTC');
        app()->instance(Clock::class, new TestClock($start));
        Gate::define('timesheet.record', fn () => true);

        $service = app(TimerService::class);
        $calls = 0;
        Event::listen(TimerStarted::class, function () use (&$calls): void {
            $calls++;
        });

        expect(fn () => $service->start($other, $task->getKey()))->toThrow(AuthorizationException::class);
        $session = $service->start($actor, $task->getKey());
        expect($calls)->toBe(1)
            ->and($session->getAttribute('state'))->toBe(TimerState::Running)
            ->and($session->getAttribute('started_at')->equalTo($start))->toBeTrue()
            ->and(app(TimerService::class)->restore($actor)?->is($session))->toBeTrue()
            ->and($service->restore($other))->toBeNull()
            ->and(fn () => $service->start($actor, $task->getKey()))->toThrow(DomainException::class);

        config()->set('timesheet.features.timer', false);
        expect(fn () => $service->restore($actor))->toThrow(AuthorizationException::class);
    } finally {
        $fixture->down();
    }
})->group('database');

it('idempotently stops into a persisted pending note without creating entries', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $actor = $fixture->employee();
        $task = $fixture->task();
        $task->project()->firstOrFail()->users()->attach($actor);
        $task->users()->attach($actor);
        $start = CarbonImmutable::parse('2026-01-01 08:00:10', 'UTC');
        $clock = new TestClock($start);
        app()->instance(Clock::class, $clock);
        Gate::define('timesheet.record', fn () => true);

        $service = app(TimerService::class);
        $service->start($actor, $task->getKey());
        expect(fn () => $service->stop($actor))->toThrow(DomainException::class)
            ->and($service->restore($actor)?->getAttribute('state'))->toBe(TimerState::Running);

        $calls = 0;
        Event::listen(TimerStopped::class, function () use (&$calls): void {
            $calls++;
        });
        $clock->instant = $start->addMinutes(8);
        $stopped = $service->stop($actor);
        $clock->instant = $start->addMinutes(25);

        expect($stopped->getAttribute('state'))->toBe(TimerState::PendingNote)
            ->and($stopped->getAttribute('stopped_at')->equalTo($start->addMinutes(8)))->toBeTrue()
            ->and($service->stop($actor)->getRawOriginal('stopped_at'))->toBe($stopped->getRawOriginal('stopped_at'))
            ->and($calls)->toBe(1)
            ->and(app(TimerService::class)->restore($actor)?->getAttribute('state'))->toBe(TimerState::PendingNote)
            ->and(fn () => $service->start($actor, $task->getKey()))->toThrow(DomainException::class)
            ->and(TimeEntry::query()->count())->toBe(0);
    } finally {
        $fixture->down();
    }
})->group('database');

it('splits at local midnight over DST, rolls back on a later cap failure and retries safely', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $actor = $fixture->employee();
        $task = $fixture->task();
        $task->project()->firstOrFail()->users()->attach($actor);
        $task->users()->attach($actor);
        config()->set('timesheet.timezone', 'America/New_York');
        Gate::define('timesheet.record', fn () => true);
        $clock = new TestClock(CarbonImmutable::parse('2026-03-08 04:55:00', 'UTC'));
        app()->instance(Clock::class, $clock);

        $timer = app(TimerService::class);
        $session = $timer->start($actor, $task->getKey());
        $operation = $session->getAttribute('operation_id');
        expect(fn () => $timer->finalize($actor, 'Activity', $operation))->toThrow(DomainException::class);

        $clock->instant = CarbonImmutable::parse('2026-03-09 04:05:00', 'UTC');
        $timer->stop($actor, $operation);
        $manual = app(TimeEntryService::class);
        $existing = $manual->createManual($actor, [
            'task_id' => $task->getKey(), 'work_date' => '2026-03-08', 'duration' => '00:01', 'activity_note' => 'Synthetic activity',
        ]);

        expect(fn () => $timer->finalize($actor, 'Activity', $operation))->toThrow(ValidationException::class)
            ->and(TimeEntry::query()->count())->toBe(1)
            ->and($timer->restore($actor)?->is($session))->toBeTrue();

        $manual->delete($actor, $existing);
        $entries = $timer->finalize($actor, 'Activity', $operation);
        expect($entries->pluck('work_date')->all())->toBe(['2026-03-07', '2026-03-08', '2026-03-09'])
            ->and($entries->pluck('duration_seconds')->all())->toBe([300, 82800, 300])
            ->and($timer->restore($actor))->toBeNull()
            ->and($timer->finalize($actor, 'Retry', $operation)->modelKeys())->toBe($entries->modelKeys());

        $clock->instant = CarbonImmutable::parse('2026-03-08 04:56:00', 'UTC');
        $overlap = $timer->start($actor, $task->getKey())->getAttribute('operation_id');
        $clock->instant = $clock->instant->addMinute();
        $timer->stop($actor, $overlap);
        expect(fn () => $timer->finalize($actor, 'Overlap', $overlap))->toThrow(ValidationException::class)
            ->and(TimeEntry::query()->count())->toBe(3);
    } finally {
        $fixture->down();
    }
})->group('database');

it('preserves revoked sessions for audited discard and scopes manager recovery', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $actor = $fixture->employee();
        $manager = $fixture->employee();
        $outsider = $fixture->employee();
        $task = $fixture->task();
        $project = $task->project()->firstOrFail();
        $project->users()->attach([$actor->getKey(), $manager->getKey()]);
        $task->users()->attach($actor);
        Gate::define('timesheet.record', fn () => true);
        Gate::define('timesheet.approve', fn () => true);
        $clock = new TestClock(CarbonImmutable::parse('2026-01-01 08:00:10', 'UTC'));
        app()->instance(Clock::class, $clock);

        $timer = app(TimerService::class);
        $operation = $timer->start($actor, $task->getKey())->getAttribute('operation_id');
        $task->users()->detach($actor);
        $clock->instant = $clock->instant->addMinute();
        $timer->stop($actor, $operation);

        expect(fn () => $timer->finalize($actor, 'Activity', $operation))->toThrow(AuthorizationException::class)
            ->and(fn () => $timer->discardFor($outsider, $actor->getKey(), 'Reason', $operation))->toThrow(AuthorizationException::class)
            ->and(fn () => $timer->discard($actor, '  ', $operation))->toThrow(ValidationException::class);
        $timer->discard($actor, 'Recording mistake', $operation);
        expect($timer->restore($actor))->toBeNull();

        $task->users()->attach($actor);
        $operation = $timer->start($actor, $task->getKey())->getAttribute('operation_id');
        $task->users()->detach($actor);
        $timer->discardFor($manager, $actor->getKey(), 'Recovery', $operation);
        expect($timer->restore($actor))->toBeNull()
            ->and(AuditEvent::query()->orderBy('id')->pluck('event')->all())->toBe(['discarded', 'recovery_discarded'])
            ->and(TimeEntry::query()->count())->toBe(0);
    } finally {
        $fixture->down();
    }
})->group('database');
