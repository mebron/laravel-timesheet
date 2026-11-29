<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\TimesheetAccess;

final readonly class TimeEntryPolicy
{
    public function __construct(private TimesheetAccess $access) {}

    public function view(Authenticatable $actor, TimeEntry $entry): bool
    {
        return ($this->owns($actor, $entry) && $this->access->allows($actor, Capability::Record))
            || $this->review($actor, $entry, Capability::Reports);
    }

    public function create(Authenticatable $actor, Task $task): bool
    {
        return $this->access->mayRecord($actor, $task);
    }

    public function update(Authenticatable $actor, TimeEntry $entry): bool
    {
        $task = $entry->task()->first();

        return $task !== null && $this->owns($actor, $entry)
            && $this->editable($entry)
            && $this->access->mayRecord($actor, $task);
    }

    public function delete(Authenticatable $actor, TimeEntry $entry): bool
    {
        return $this->owns($actor, $entry) && $this->editable($entry)
            && $this->access->allows($actor, Capability::Record);
    }

    public function approve(Authenticatable $actor, TimeEntry $entry): bool
    {
        return ! $this->owns($actor, $entry) && $this->review($actor, $entry, Capability::Approve);
    }

    public function reopen(Authenticatable $actor, TimeEntry $entry): bool
    {
        return $this->review($actor, $entry, Capability::Reopen);
    }

    private function owns(Authenticatable $actor, TimeEntry $entry): bool
    {
        $actorId = $actor->getAuthIdentifier();
        $ownerId = $entry->getAttribute('user_id');

        return (is_int($actorId) || is_string($actorId)) && (is_int($ownerId) || is_string($ownerId))
            && (string) $actorId === (string) $ownerId;
    }

    private function editable(TimeEntry $entry): bool
    {
        return in_array($entry->getAttribute('status'), [EntryStatus::Draft, EntryStatus::Returned], true);
    }

    private function review(Authenticatable $actor, TimeEntry $entry, Capability $capability): bool
    {
        $task = $entry->task()->first();

        return $task !== null && $this->access->mayReview($actor, $capability, $task);
    }
}
