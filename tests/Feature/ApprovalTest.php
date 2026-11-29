<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\ApprovalService;
use Mebron\Timesheet\Tests\RecordsFixture;

it('enforces approval transitions atomically with scoped reviewers and preserves the audit history', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $owner = $fixture->employee();
        $reviewer = $fixture->employee();
        $task = $fixture->task();
        $foreignTask = $fixture->task('OUTSIDE');
        $task->project()->firstOrFail()->users()->attach([$owner->getKey(), $reviewer->getKey()]);
        Gate::define('timesheet.record', fn ($actor) => $actor->is($owner));
        Gate::define('timesheet.approve', fn () => true);
        Gate::define('timesheet.reopen', fn ($actor) => $actor->is($reviewer));

        $make = function ($entryTask) use ($owner): TimeEntry {
            $entry = new TimeEntry;
            $entry->forceFill([
                'user_id' => $owner->getKey(), 'task_id' => $entryTask->getKey(), 'work_date' => '2026-01-01',
                'duration_seconds' => 60, 'activity_note' => 'Synthetic activity',
                'entry_type' => EntryType::Manual, 'status' => EntryStatus::Draft,
            ])->save();

            return $entry;
        };
        $entry = $make($task);
        $other = $make($task);
        $foreign = $make($foreignTask);
        $approval = app(ApprovalService::class);

        $approval->submit($owner, [$entry->getKey(), $foreign->getKey()]);
        expect(fn () => $approval->approve($owner, [$entry->getKey()]))->toThrow(AuthorizationException::class)
            ->and(fn () => $approval->approve($reviewer, [$entry->getKey(), $foreign->getKey()]))->toThrow(AuthorizationException::class)
            ->and(fn () => $approval->approve($reviewer, [$entry->getKey(), $other->getKey()]))->toThrow(ValidationException::class)
            ->and($entry->fresh()->getAttribute('status'))->toBe(EntryStatus::Submitted)
            ->and(AuditEvent::query()->where('event', 'approved')->exists())->toBeFalse();

        $approval->return($reviewer, [$entry->getKey()], 'Please clarify');
        expect($entry->fresh()->getAttribute('returned_reason'))->toBe('Please clarify')
            ->and($entry->fresh()->getAttribute('status'))->toBe(EntryStatus::Returned);

        $approval->submit($owner, [$entry->getKey(), $other->getKey()]);
        $approval->approve($reviewer, [$other->getKey(), $entry->getKey()]);
        expect($entry->fresh()->getAttribute('approved_by'))->toBe($reviewer->getKey())
            ->and($entry->fresh()->getAttribute('approved_at'))->not->toBeNull()
            ->and(fn () => $approval->reopen($reviewer, [$entry->getKey()], ' '))->toThrow(ValidationException::class);

        $approval->reopen($reviewer, [$entry->getKey()], 'Correct approved activity');
        expect($entry->fresh()->getAttribute('status'))->toBe(EntryStatus::Returned)
            ->and($entry->fresh()->getAttribute('approved_by'))->toBeNull()
            ->and($entry->fresh()->getAttribute('approved_at'))->toBeNull()
            ->and($other->fresh()->getAttribute('status'))->toBe(EntryStatus::Approved)
            ->and(AuditEvent::query()->where('subject_id', $entry->getKey())->orderBy('id')->pluck('event')->all())
            ->toBe(['submitted', 'returned', 'submitted', 'approved', 'reopened']);

        config()->set('timesheet.features.approval', false);
        expect(fn () => $approval->submit($owner, [$entry->getKey()]))->toThrow(AuthorizationException::class);
    } finally {
        $fixture->down();
    }
})->group('database');
