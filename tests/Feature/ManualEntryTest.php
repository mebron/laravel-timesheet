<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Events\TimeEntryCreated;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\TimeEntryService;
use Mebron\Timesheet\Tests\RecordsFixture;

it('creates authorized manual entries and enforces the actual local day length', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        config()->set('timesheet.timezone', 'America/New_York');
        app()->instance(Clock::class, new class implements Clock
        {
            public function now(): CarbonImmutable
            {
                return CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC');
            }
        });
        $employee = $fixture->employee();
        $outsider = $fixture->employee();
        $task = $fixture->task();
        $project = $task->project()->firstOrFail();
        Gate::define('timesheet.record', fn () => true);

        $service = app(TimeEntryService::class);
        $data = [
            'work_date' => '2026-03-08',
            'task_id' => $task->getKey(),
            'duration' => '22:30',
            'activity_note' => '  Synthetic activity  ',
            'user_id' => $outsider->getKey(),
            'status' => 'approved',
        ];

        $project->users()->attach($employee);
        expect(fn () => $service->createManual($employee, $data))->toThrow(AuthorizationException::class);
        $task->users()->attach($employee);
        expect(fn () => $service->createManual($outsider, $data))->toThrow(AuthorizationException::class);

        $events = [];
        Event::listen(TimeEntryCreated::class, function (TimeEntryCreated $event) use (&$events): void {
            $events[] = $event->entryId;
        });

        $entry = DB::transaction(function () use ($service, $employee, $data, &$events): TimeEntry {
            $entry = $service->createManual($employee, $data);
            expect($events)->toBe([]);

            return $entry;
        });

        expect($events)->toBe([$entry->getKey()])
            ->and($entry->getAttribute('user_id'))->toBe($employee->getKey())
            ->and($entry->getAttribute('activity_note'))->toBe('Synthetic activity')
            ->and($entry->getAttribute('duration_seconds'))->toBe(81000)
            ->and($entry->getAttribute('entry_type'))->toBe(EntryType::Manual)
            ->and($entry->getAttribute('status'))->toBe(EntryStatus::Draft)
            ->and($entry->getAttribute('started_at'))->toBeNull();

        $service->createManual($employee, array_replace($data, ['duration' => '00:30']));
        expect(fn () => $service->createManual($employee, array_replace($data, ['duration' => '00:01'])))->toThrow(ValidationException::class)
            ->and(fn () => $service->createManual($employee, array_replace($data, ['duration' => '00:00'])))->toThrow(ValidationException::class)
            ->and(fn () => $service->createManual($employee, array_replace($data, ['duration' => '00:60'])))->toThrow(ValidationException::class)
            ->and(fn () => $service->createManual($employee, array_replace($data, ['work_date' => '2026-03-11'])))->toThrow(ValidationException::class)
            ->and(fn () => $service->createManual($employee, array_replace($data, ['activity_note' => '   '])))->toThrow(ValidationException::class);

        $project->forceFill(['archived_at' => now('UTC')])->save();
        expect(fn () => $service->createManual($employee, $data))->toThrow(AuthorizationException::class);
        config()->set('timesheet.features.manual', false);
        expect(fn () => $service->createManual($employee, []))->toThrow(AuthorizationException::class)
            ->and(TimeEntry::query()->count())->toBe(2);
    } finally {
        $fixture->down();
    }
})->group('database');

it('changes or removes only owned editable manual entries and audits successful writes', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $owner = $fixture->employee();
        $other = $fixture->employee();
        $task = $fixture->task();
        $task->project()->firstOrFail()->users()->attach([$owner->getKey(), $other->getKey()]);
        $task->users()->attach([$owner->getKey(), $other->getKey()]);
        Gate::define('timesheet.record', fn () => true);

        $service = app(TimeEntryService::class);
        $data = [
            'work_date' => '2026-01-03',
            'task_id' => $task->getKey(),
            'duration' => '12:00',
            'activity_note' => 'Synthetic activity',
        ];
        $entry = $service->createManual($owner, $data);
        $service->createManual($owner, $data);

        expect(fn () => $service->update($other, $entry, $data))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->delete($other, $entry))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->update($owner, $entry, array_replace($data, ['duration' => '12:01'])))->toThrow(ValidationException::class);

        $entry->forceFill(['status' => EntryStatus::Approved])->save();
        expect(fn () => $service->update($owner, $entry, $data))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->delete($owner, $entry))->toThrow(AuthorizationException::class);

        $entry->forceFill(['status' => EntryStatus::Returned])->save();
        $edited = $service->update($owner, $entry, array_replace($data, [
            'activity_note' => 'Updated',
            'status' => 'draft',
            'user_id' => $other->getKey(),
        ]));

        expect($edited->getAttribute('activity_note'))->toBe('Updated')
            ->and($edited->getAttribute('status'))->toBe(EntryStatus::Returned)
            ->and($edited->getAttribute('user_id'))->toBe($owner->getKey());
        $service->delete($owner, $entry);
        expect($entry->fresh())->toBeNull()
            ->and(TimeEntry::query()->count())->toBe(1)
            ->and(DB::table('timesheet_audit_events')->orderBy('id')->pluck('event')->all())->toBe(['updated', 'deleted']);
    } finally {
        $fixture->down();
    }
})->group('database');

it('rate limits writes per authenticated user without throttling other staff', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        config()->set('timesheet.write_limits.attempts', 1);
        $actor = $fixture->employee();
        $other = $fixture->employee();
        $task = $fixture->task();
        $task->project()->firstOrFail()->users()->attach([$actor->getKey(), $other->getKey()]);
        $task->users()->attach([$actor->getKey(), $other->getKey()]);
        Gate::define('timesheet.record', fn () => true);

        $data = [
            'work_date' => '2026-01-03', 'task_id' => $task->getKey(),
            'duration' => '00:10', 'activity_note' => 'Synthetic',
        ];
        $service = app(TimeEntryService::class);
        $service->createManual($actor, $data);
        expect(fn () => $service->createManual($actor, $data))->toThrow(ThrottleRequestsException::class);
        $service->createManual($other, $data);
        expect(TimeEntry::query()->count())->toBe(2);
    } finally {
        $fixture->down();
    }
});
