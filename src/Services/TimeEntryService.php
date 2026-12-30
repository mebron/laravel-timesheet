<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Events\TimeEntryCreated;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Support\RecordingScope;
use Mebron\Timesheet\Support\WorkCalendar;

final readonly class TimeEntryService
{
    public function __construct(
        private RecordingScope $recording,
        private WorkCalendar $calendar,
        private AuditLog $audit,
        private WriteRateLimiter $rateLimiter,
    ) {}

    /** @param array<string, mixed> $data */
    public function createManual(Authenticatable $actor, array $data): TimeEntry
    {
        $this->recording->authorize($actor, 'manual');
        $this->rateLimiter->consume($actor);
        [$taskId, $day, $seconds, $note] = $this->manualFields($data);

        return DB::transaction(function () use ($actor, $taskId, $day, $seconds, $note): TimeEntry {
            $user = $this->recording->lockActor($actor);
            $this->recording->lockRecordableTask($user, $taskId);
            $id = (int) $user->getKey();
            $this->recording->checkDailyTotal($id, $day, $seconds);

            $entry = new TimeEntry;
            $entry->forceFill([
                'user_id' => $id,
                'task_id' => $taskId,
                'work_date' => $day->toDateString(),
                'duration_seconds' => $seconds,
                'activity_note' => $note,
                'entry_type' => EntryType::Manual,
                'status' => EntryStatus::Draft,
            ])->save();

            event(new TimeEntryCreated((int) $entry->getKey()));

            return $entry;
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function update(Authenticatable $actor, TimeEntry $entry, array $data): TimeEntry
    {
        $type = $this->authorizeType($actor, $entry);
        $this->rateLimiter->consume($actor);

        return DB::transaction(function () use ($actor, $entry, $type, $data): TimeEntry {
            $user = $this->recording->lockActor($actor);
            $locked = $this->lockEditableEntry($entry, $type, (int) $user->getKey());
            $previous = (int) $locked->getAttribute('duration_seconds');

            [$taskId, $day, $seconds, $note] = $this->manualFields($data);
            if ($type === EntryType::Timer) {
                $seconds = $this->timedSeconds($locked, $day, $seconds);
            }
            $taskIds = array_unique([(int) $locked->getAttribute('task_id'), $taskId]);
            sort($taskIds);
            foreach ($taskIds as $id) {
                $this->recording->lockRecordableTask($user, $id);
            }

            $this->recording->checkDailyTotal((int) $user->getKey(), $day, $seconds, (int) $locked->getKey());
            $locked->forceFill([
                'task_id' => $taskId,
                'work_date' => $day->toDateString(),
                'duration_seconds' => $seconds,
                'activity_note' => $note,
            ])->save();
            $this->audit->record($user, $locked, 'updated', null, $previous === $seconds ? [] : ['previous_seconds' => $previous, 'seconds' => $seconds]);

            return $locked;
        }, 3);
    }

    public function delete(Authenticatable $actor, TimeEntry $entry): void
    {
        $type = $this->authorizeType($actor, $entry);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $entry, $type): void {
            $user = $this->recording->lockActor($actor);
            $locked = $this->lockEditableEntry($entry, $type, (int) $user->getKey());

            $this->recording->authorize($user, $type->value);
            $this->audit->record($user, $locked, 'deleted');
            $locked->delete();
        }, 3);
    }

    /** Each entry type is corrected under the feature that recorded it. */
    private function authorizeType(Authenticatable $actor, TimeEntry $entry): EntryType
    {
        $type = $entry->getAttribute('entry_type');

        if (! $type instanceof EntryType) {
            throw new AuthorizationException;
        }

        $this->recording->authorize($actor, $type->value);

        return $type;
    }

    /**
     * Timed activity keeps its day and may only be shortened. The form works in minutes, so an
     * unchanged duration keeps the recorded seconds.
     */
    private function timedSeconds(TimeEntry $entry, CarbonImmutable $day, int $seconds): int
    {
        if ($day->toDateString() !== $entry->getAttribute('work_date')) {
            throw ValidationException::withMessages(['work_date' => (string) __('timesheet::validation.timer_day')]);
        }

        $recorded = (int) $entry->getAttribute('duration_seconds');

        if ($seconds === intdiv($recorded, 60) * 60) {
            return $recorded;
        }

        $start = $entry->getAttribute('started_at');
        $stop = $entry->getAttribute('stopped_at');
        $timed = $start === null || $stop === null ? $recorded : $stop->getTimestamp() - $start->getTimestamp();

        if ($seconds > $timed) {
            throw ValidationException::withMessages(['duration' => (string) __('timesheet::validation.timer_duration')]);
        }

        return $seconds;
    }

    private function lockEditableEntry(TimeEntry $entry, EntryType $type, int $userId): TimeEntry
    {
        return TimeEntry::query()
            ->whereKey($entry->getKey())
            ->where('user_id', $userId)
            ->where('entry_type', $type->value)
            ->whereIn('status', [EntryStatus::Draft->value, EntryStatus::Returned->value])
            ->lockForUpdate()->first() ?? throw new AuthorizationException;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{int, CarbonImmutable, int, string}
     */
    private function manualFields(array $data): array
    {
        Validator::make($data, [
            'task_id' => ['required', 'integer', 'min:1'],
            'work_date' => ['required', 'date_format:Y-m-d'],
            'duration' => ['required', 'string', 'regex:/\\A[0-9]{2}:[0-5][0-9]\\z/'],
            'activity_note' => ['required', 'string'],
        ])->validate();

        $day = $this->calendar->day((string) $data['work_date']);

        if ($day->toDateString() > $this->calendar->today()->toDateString()) {
            throw ValidationException::withMessages(['work_date' => (string) __('timesheet::validation.future_day')]);
        }

        [$hours, $minutes] = explode(':', (string) $data['duration']);

        return [
            (int) $data['task_id'],
            $day,
            ((int) $hours * 60 + (int) $minutes) * 60,
            $this->recording->note((string) $data['activity_note']),
        ];
    }
}
