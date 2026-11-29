<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Enums\TimerState;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Models\TimerSession;
use Mebron\Timesheet\Tests\RecordsFixture;

it('enforces session and entry uniqueness while storing UTC instants and immutable audit events', function (): void {
    $fixture = new RecordsFixture;
    try {
        $fixture->up();
        $employee = $fixture->employee();
        $other = $fixture->employee();
        $task = $fixture->task();
        $operation = Str::uuid()->toString();
        $instant = CarbonImmutable::parse('2026-01-01T01:00:00+05:30');

        $session = [
            'user_id' => $employee->getKey(),
            'task_id' => $task->getKey(),
            'operation_id' => $operation,
            'started_at' => $instant,
            'state' => TimerState::Running,
        ];

        (new TimerSession)->forceFill($session)->save();
        $saved = TimerSession::query()->firstOrFail();
        expect($saved->getRawOriginal('started_at'))->toBe('2025-12-31 19:30:00')
            ->and($saved->getAttribute('started_at')->toIso8601String())->toBe('2025-12-31T19:30:00+00:00')
            ->and(fn () => (new TimerSession)->forceFill(array_replace($session, ['operation_id' => Str::uuid()->toString()]))->save())
            ->toThrow(QueryException::class)
            ->and(fn () => (new TimerSession)->forceFill(array_replace($session, ['user_id' => $other->getKey()]))->save())
            ->toThrow(QueryException::class);

        $entry = [
            'user_id' => $employee->getKey(),
            'task_id' => $task->getKey(),
            'operation_id' => $operation,
            'segment_no' => 1,
            'work_date' => '2026-01-01',
            'duration_seconds' => 60,
            'activity_note' => 'Synthetic note',
            'entry_type' => EntryType::Timer,
            'status' => EntryStatus::Draft,
            'started_at' => $instant,
            'stopped_at' => $instant->addMinute(),
        ];

        (new TimeEntry)->forceFill($entry)->save();
        (new TimeEntry)->forceFill(array_replace($entry, ['segment_no' => 2]))->save();
        expect(fn () => (new TimeEntry)->forceFill($entry)->save())->toThrow(QueryException::class)
            ->and(fn () => $employee->delete())->toThrow(QueryException::class)
            ->and(fn () => $task->delete())->toThrow(QueryException::class);

        $audit = new AuditEvent;
        $audit->forceFill([
            'actor_id' => $employee->getKey(),
            'subject_type' => 'timer',
            'subject_id' => $saved->getKey(),
            'event' => 'created',
            'metadata' => ['fixture' => true],
            'created_at' => $instant,
        ])->save();
        expect($audit->fresh()->getAttribute('metadata'))->toBe(['fixture' => true])
            ->and(fn () => $audit->forceFill(['event' => 'changed'])->save())->toThrow(LogicException::class)
            ->and(fn () => $audit->delete())->toThrow(LogicException::class)
            ->and(DB::table('timesheet_audit_events')->count())->toBe(1);
    } finally {
        $fixture->down();
    }
})->group('database');
