<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Services\TimeEntryService;
use Mebron\Timesheet\Services\TimerService;
use Mebron\Timesheet\Services\TimesheetSummaryService;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

it('summarizes finalized owned entries in the configured work week', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $actor = $fixture->employee();
        $other = $fixture->employee();
        $forbidden = $fixture->employee();
        $task = $fixture->task();
        $task->project()->firstOrFail()->users()->attach([$actor->getKey(), $other->getKey()]);
        $task->users()->attach([$actor->getKey(), $other->getKey()]);

        config()->set('timesheet.week_starts_on', 7);
        $clock = new TestClock(CarbonImmutable::parse('2026-01-06 12:00:00', 'UTC'));
        app()->instance(Clock::class, $clock);
        Gate::define('timesheet.record', fn ($user) => ! $user->is($forbidden));

        $data = ['task_id' => $task->getKey(), 'work_date' => '2026-01-04', 'duration' => '01:30', 'activity_note' => 'Synthetic'];
        $entries = app(TimeEntryService::class);
        $entries->createManual($actor, $data);
        $entries->createManual($actor, array_replace($data, ['duration' => '00:15']));
        $entries->createManual($actor, array_replace($data, ['work_date' => '2026-01-03']));
        $entries->createManual($other, $data);

        $timer = app(TimerService::class);
        $timer->start($actor, $task->getKey());
        $clock->instant = $clock->instant->addHour();
        $timer->stop($actor);

        $summaries = app(TimesheetSummaryService::class);
        $week = $summaries->weekly($actor);
        expect($week->startDate)->toBe('2026-01-04')
            ->and($week->endDate)->toBe('2026-01-10')
            ->and($week->totalSeconds)->toBe(6300)
            ->and($week->secondsByDateAndTask)->toBe(['2026-01-04' => [$task->getKey() => 6300]])
            ->and($summaries->daily($actor)->totalSeconds)->toBe(0)
            ->and($summaries->daily($actor, '2026-01-04')->totalSeconds)->toBe(6300)
            ->and(fn () => $summaries->weekly($actor, '2026-02-30'))->toThrow(ValidationException::class)
            ->and(fn () => $summaries->weekly($forbidden))->toThrow(AuthorizationException::class);
    } finally {
        $fixture->down();
    }
})->group('database');
