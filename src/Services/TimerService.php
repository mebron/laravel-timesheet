<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Enums\TimerState;
use Mebron\Timesheet\Events\TimeEntryCreated;
use Mebron\Timesheet\Events\TimerStarted;
use Mebron\Timesheet\Events\TimerStopped;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Models\TimerSession;
use Mebron\Timesheet\Support\RecordingScope;
use Mebron\Timesheet\Support\WorkCalendar;

final readonly class TimerService
{
    public function __construct(
        private RecordingScope $recording,
        private Clock $clock,
        private WorkCalendar $calendar,
        private AuditLog $audit,
        private TimesheetAccess $access,
        private WriteRateLimiter $rateLimiter,
    ) {}

    public function start(Authenticatable $actor, int $taskId): TimerSession
    {
        $this->recording->authorize($actor, 'timer');
        $this->rateLimiter->consume($actor);

        try {
            return DB::transaction(function () use ($actor, $taskId): TimerSession {
                $user = $this->recording->lockActor($actor);
                $id = (int) $user->getKey();

                if (TimerSession::query()->where('user_id', $id)->lockForUpdate()->first() !== null) {
                    throw new DomainException((string) __('timesheet::timer.conflict'));
                }

                $this->recording->lockRecordableTask($user, $taskId);
                $session = new TimerSession;
                $session->forceFill([
                    'user_id' => $id,
                    'task_id' => $taskId,
                    'state' => TimerState::Running,
                    'started_at' => $this->clock->now(),
                    'operation_id' => Str::uuid()->toString(),
                ])->save();
                event(new TimerStarted((int) $session->getKey()));

                return $session;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            throw new DomainException((string) __('timesheet::timer.conflict'), previous: $exception);
        }
    }

    public function restore(Authenticatable $actor): ?TimerSession
    {
        $this->recording->authorize($actor, 'timer');

        return TimerSession::query()->where('user_id', $actor->getAuthIdentifier())->first();
    }

    public function stop(Authenticatable $actor, ?string $operationId = null): TimerSession
    {
        $this->recording->authorize($actor, 'timer');
        $this->rateLimiter->consume($actor);

        return DB::transaction(function () use ($actor, $operationId): TimerSession {
            $user = $this->recording->lockActor($actor);
            $session = $this->lockedSession((int) $user->getKey(), $operationId);

            if ($session->getAttribute('state') === TimerState::PendingNote) {
                return $session;
            }

            $startedAt = $session->getAttribute('started_at');
            $stoppedAt = $this->clock->now()->setMicrosecond(0);

            if (! $startedAt instanceof CarbonImmutable || $stoppedAt <= $startedAt) {
                throw new DomainException((string) __('timesheet::timer.no_elapsed_time'));
            }

            $session->forceFill(['stopped_at' => $stoppedAt, 'state' => TimerState::PendingNote])->save();
            event(new TimerStopped((int) $session->getKey()));

            return $session;
        }, 3);
    }

    /** @return Collection<int, TimeEntry> */
    public function finalize(Authenticatable $actor, string $note, string $operationId): Collection
    {
        $this->recording->authorize($actor, 'timer');
        $this->rateLimiter->consume($actor);
        $operationId = $this->operation($operationId);

        return DB::transaction(function () use ($actor, $note, $operationId): Collection {
            $user = $this->recording->lockActor($actor);
            $id = (int) $user->getKey();

            $session = TimerSession::query()->where('user_id', $id)->where('operation_id', $operationId)
                ->lockForUpdate()->first();

            if ($session === null) {
                $entries = TimeEntry::query()->where('user_id', $id)->where('operation_id', $operationId)
                    ->orderBy('segment_no')->get();

                return $entries->isNotEmpty() ? $entries : throw new DomainException((string) __('timesheet::timer.missing'));
            }

            $start = $session->getAttribute('started_at');
            $stop = $session->getAttribute('stopped_at');
            if ($session->getAttribute('state') !== TimerState::PendingNote
                || ! $start instanceof CarbonImmutable || ! $stop instanceof CarbonImmutable || $stop <= $start) {
                throw new DomainException((string) __('timesheet::timer.not_stopped'));
            }

            $taskId = (int) $session->getAttribute('task_id');
            $this->recording->lockRecordableTask($user, $taskId);
            $cleanNote = $this->recording->note($note);

            if (TimeEntry::query()->where('user_id', $id)->where('entry_type', EntryType::Timer->value)
                ->where('started_at', '<', $stop->utc()->toDateTimeString())
                ->where('stopped_at', '>', $start->utc()->toDateTimeString())->exists()) {
                throw ValidationException::withMessages(['duration' => (string) __('timesheet::timer.overlap')]);
            }

            $entries = new Collection;
            $zone = $this->calendar->timezone();
            for ($cursor = $start; $cursor < $stop; $cursor = $end) {
                $local = $cursor->setTimezone($zone);
                $boundary = $local->addDay()->startOfDay()->utc();
                $end = $boundary < $stop ? $boundary : $stop;
                $seconds = $end->getTimestamp() - $cursor->getTimestamp();
                $day = $this->calendar->day($local->toDateString());
                $this->recording->checkDailyTotal($id, $day, $seconds);

                $entry = new TimeEntry;
                $entry->forceFill([
                    'user_id' => $id,
                    'task_id' => $taskId,
                    'work_date' => $day->toDateString(),
                    'started_at' => $cursor,
                    'stopped_at' => $end,
                    'duration_seconds' => $seconds,
                    'activity_note' => $cleanNote,
                    'entry_type' => EntryType::Timer,
                    'status' => EntryStatus::Draft,
                    'operation_id' => $operationId,
                    'segment_no' => $entries->count() + 1,
                ])->save();
                $entries->push($entry);
                event(new TimeEntryCreated((int) $entry->getKey()));
            }

            $session->delete();

            return $entries;
        }, 3);
    }

    public function discard(Authenticatable $actor, string $reason, string $operationId): void
    {
        $this->recording->authorize($actor, 'timer');
        $this->rateLimiter->consume($actor);
        $operationId = $this->operation($operationId);
        $reason = $this->discardReason($reason);

        DB::transaction(function () use ($actor, $reason, $operationId): void {
            $user = $this->recording->lockActor($actor);
            $session = $this->lockedSession((int) $user->getKey(), $operationId);
            $this->audit->record($user, $session, 'discarded', $reason);
            $session->delete();
        }, 3);
    }

    public function discardFor(Authenticatable $actor, int $userId, string $reason, string $operationId): void
    {
        if (! $this->access->allows($actor, Capability::Approve) && ! $this->access->allows($actor, Capability::Manage)) {
            throw new AuthorizationException;
        }

        $this->rateLimiter->consume($actor);
        $operationId = $this->operation($operationId);
        $reason = $this->discardReason($reason);

        DB::transaction(function () use ($actor, $userId, $reason, $operationId): void {
            $this->recording->lockUser($userId);
            $session = $this->lockedSession($userId, $operationId);
            $task = $this->recording->lockTask((int) $session->getAttribute('task_id'));

            if (! $this->access->allows($actor, Capability::Manage)
                && ! $this->access->mayReview($actor, Capability::Approve, $task)) {
                throw new AuthorizationException;
            }

            $this->audit->record($actor, $session, 'recovery_discarded', $reason, ['user_id' => $userId]);
            $session->delete();
        }, 3);
    }

    private function operation(string $operationId): string
    {
        if (! Str::isUuid($operationId)) {
            throw ValidationException::withMessages(['operation_id' => (string) __('timesheet::timer.invalid_operation')]);
        }

        return strtolower($operationId);
    }

    private function discardReason(string $reason): string
    {
        $reason = preg_replace('/\A\s+|\s+\z/u', '', $reason);

        if ($reason === null || $reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['reason' => (string) __('timesheet::timer.invalid_reason')]);
        }

        return $reason;
    }

    private function lockedSession(int $userId, ?string $operationId = null): TimerSession
    {
        $query = TimerSession::query()->where('user_id', $userId);

        if ($operationId !== null) {
            $query->where('operation_id', $this->operation($operationId));
        }

        return $query->lockForUpdate()->first()
            ?? throw new DomainException((string) __('timesheet::timer.missing'));
    }
}
