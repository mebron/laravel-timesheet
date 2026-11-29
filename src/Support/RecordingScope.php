<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Support;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\TimesheetAccess;

final readonly class RecordingScope
{
    public function __construct(
        private Repository $config,
        private HostUser $host,
        private TimesheetAccess $access,
        private WorkCalendar $calendar,
    ) {}

    public function authorize(Authenticatable $actor, string $feature): void
    {
        if ($this->config->get('timesheet.features.'.$feature) !== true
            || ! $this->access->allows($actor, Capability::Record)) {
            throw new AuthorizationException;
        }
    }

    /** Acquire inside a transaction before reading time or timer session state. */
    public function lockActor(Authenticatable $actor): Model&Authenticatable
    {
        return $this->lockUser((int) $actor->getAuthIdentifier());
    }

    /** @internal Acquire only after authorizing the operation on the target user. */
    public function lockUser(int $id): Model&Authenticatable
    {
        return $this->host->model()->newQuery()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /** Acquire the hierarchy from task to client before checking current assignments. */
    public function lockRecordableTask(Authenticatable $actor, int $taskId): Task
    {
        $task = $this->lockTask($taskId);

        if (! $this->access->mayRecord($actor, $task)) {
            throw new AuthorizationException;
        }

        return $task;
    }

    public function lockTask(int $taskId): Task
    {
        $task = Task::query()->lockForUpdate()->find($taskId);

        if ($task === null) {
            throw new AuthorizationException;
        }

        $project = $task->project()->lockForUpdate()->firstOrFail();
        $project->client()->lockForUpdate()->firstOrFail();

        return $task;
    }

    public function note(string $note): string
    {
        $note = preg_replace('/\\A\\s+|\\s+\\z/u', '', $note);

        if ($note === null || $note === '' || mb_strlen($note) > 4000) {
            throw ValidationException::withMessages(['activity_note' => (string) __('timesheet::validation.activity_note')]);
        }

        return $note;
    }

    public function checkDailyTotal(int $userId, CarbonImmutable $day, int $seconds, ?int $except = null): void
    {
        $entries = TimeEntry::query()->where('user_id', $userId)->where('work_date', $day->toDateString());

        if ($except !== null) {
            $entries->whereKeyNot($except);
        }

        if ($seconds <= 0 || (int) $entries->sum('duration_seconds') + $seconds > $this->calendar->daySeconds($day)) {
            throw ValidationException::withMessages(['duration' => (string) __('timesheet::validation.daily_limit')]);
        }
    }
}
