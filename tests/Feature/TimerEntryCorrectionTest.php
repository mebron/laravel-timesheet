<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\ApprovalService;
use Mebron\Timesheet\Services\TimeEntryService;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

function withTimerEntry(Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-07-20 09:00:00', 'UTC')));
        $staff = $fixture->employee();
        $manager = $fixture->employee();
        $task = $fixture->task();
        $task->project()->firstOrFail()->users()->attach([$staff->getKey(), $manager->getKey()]);
        $task->users()->attach($staff);
        Gate::define('timesheet.record', fn ($actor) => $actor->is($staff));
        Gate::define('timesheet.approve', fn ($actor) => $actor->is($manager));

        $entry = new TimeEntry;
        $entry->forceFill([
            'user_id' => $staff->getKey(), 'task_id' => $task->getKey(), 'work_date' => '2026-07-19',
            'started_at' => '2026-07-19 08:00:00', 'stopped_at' => '2026-07-19 10:00:30', 'duration_seconds' => 7230,
            'activity_note' => 'Wrong note', 'entry_type' => EntryType::Timer, 'status' => EntryStatus::Submitted,
        ])->save();
        app(ApprovalService::class)->return($manager, [(int) $entry->getKey()], 'Fix the note');

        $test($staff, $entry->refresh(), [
            'task_id' => $task->getKey(), 'work_date' => '2026-07-19', 'duration' => '02:00', 'activity_note' => 'Right note',
        ]);
    } finally {
        $fixture->down();
    }
}

it('corrects the note of a returned timer entry without losing its seconds', function (): void {
    withTimerEntry(function ($staff, TimeEntry $entry, array $data): void {
        $updated = app(TimeEntryService::class)->update($staff, $entry, $data);

        expect($updated->getAttribute('activity_note'))->toBe('Right note')
            ->and($updated->getAttribute('duration_seconds'))->toBe(7230)
            ->and($updated->getAttribute('entry_type'))->toBe(EntryType::Timer);
    });
});

it('shortens a timer entry but never extends it past the timed interval or moves its day', function (): void {
    withTimerEntry(function ($staff, TimeEntry $entry, array $data): void {
        $service = app(TimeEntryService::class);

        expect(fn () => $service->update($staff, $entry, ['duration' => '02:01'] + $data))->toThrow(ValidationException::class)
            ->and(fn () => $service->update($staff, $entry, ['work_date' => '2026-07-18'] + $data))->toThrow(ValidationException::class);

        $updated = $service->update($staff, $entry, ['duration' => '01:15'] + $data);
        $audit = AuditEvent::query()->where('subject_type', 'TimeEntry')->where('event', 'updated')->sole();

        expect($updated->getAttribute('duration_seconds'))->toBe(4500)
            ->and($updated->getAttribute('stopped_at')->toDateTimeString())->toBe('2026-07-19 10:00:30')
            ->and($audit->getAttribute('metadata'))->toBe(['previous_seconds' => 7230, 'seconds' => 4500]);
    });
});

it('deletes a returned timer entry but keeps submitted ones and disabled timers locked', function (): void {
    withTimerEntry(function ($staff, TimeEntry $entry, array $data): void {
        $service = app(TimeEntryService::class);

        $entry->forceFill(['status' => EntryStatus::Submitted])->save();
        expect(fn () => $service->update($staff, $entry, $data))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->delete($staff, $entry))->toThrow(AuthorizationException::class);

        $entry->forceFill(['status' => EntryStatus::Returned])->save();
        config()->set('timesheet.features.timer', false);
        expect(fn () => $service->delete($staff, $entry))->toThrow(AuthorizationException::class);

        config()->set('timesheet.features.timer', true);
        $service->delete($staff, $entry);
        expect(TimeEntry::query()->count())->toBe(0);
    });
});
