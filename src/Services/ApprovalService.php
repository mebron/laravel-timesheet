<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\ApprovalTransition;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Events\TimeEntryApproved;
use Mebron\Timesheet\Events\TimeEntryReopened;
use Mebron\Timesheet\Events\TimeEntryReturned;
use Mebron\Timesheet\Events\TimeEntrySubmitted;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Support\RecordingScope;

final readonly class ApprovalService
{
    public function __construct(
        private Repository $config,
        private TimesheetAccess $access,
        private RecordingScope $recording,
        private AuditLog $audit,
        private Clock $clock,
        private WriteRateLimiter $rateLimiter,
    ) {}

    /** @param list<int> $entryIds
     * @return Collection<int, TimeEntry>
     */
    public function submit(Authenticatable $actor, array $entryIds): Collection
    {
        return $this->transition($actor, $entryIds, ApprovalTransition::Submit);
    }

    /** @param list<int> $entryIds
     * @return Collection<int, TimeEntry>
     */
    public function approve(Authenticatable $actor, array $entryIds): Collection
    {
        return $this->transition($actor, $entryIds, ApprovalTransition::Approve);
    }

    /** @param list<int> $entryIds
     * @return Collection<int, TimeEntry>
     */
    public function return(Authenticatable $actor, array $entryIds, string $reason): Collection
    {
        return $this->transition($actor, $entryIds, ApprovalTransition::Return, $reason);
    }

    /** @param list<int> $entryIds
     * @return Collection<int, TimeEntry>
     */
    public function reopen(Authenticatable $actor, array $entryIds, string $reason): Collection
    {
        return $this->transition($actor, $entryIds, ApprovalTransition::Reopen, $reason);
    }

    /** @param list<int> $entryIds
     * @return Collection<int, TimeEntry>
     */
    private function transition(Authenticatable $actor, array $entryIds, ApprovalTransition $transition, ?string $reason = null): Collection
    {
        if ($this->config->get('timesheet.features.approval') !== true || ! $this->access->allows($actor, $transition->capability())) {
            throw new AuthorizationException;
        }

        $this->rateLimiter->consume($actor);

        if ($entryIds === [] || count($entryIds) > 500 || min($entryIds) < 1) {
            throw ValidationException::withMessages(['entries' => (string) __('timesheet::approval.selection')]);
        }

        if ($reason !== null) {
            $reason = preg_replace('/\\A\\s+|\\s+\\z/u', '', $reason);
            if ($reason === null || $reason === '' || mb_strlen($reason) > 1000) {
                throw ValidationException::withMessages(['reason' => (string) __('timesheet::approval.reason')]);
            }
        }

        $ids = array_values(array_unique($entryIds));
        $owners = TimeEntry::query()->whereKey($ids)->distinct()->pluck('user_id')->map(intval(...))->all();
        sort($owners);

        return DB::transaction(function () use ($actor, $ids, $owners, $transition, $reason): Collection {
            foreach ($owners as $owner) {
                $this->recording->lockUser($owner);
            }

            $entries = TimeEntry::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            if ($entries->count() !== count($ids)) {
                throw new AuthorizationException;
            }

            $tasks = $transition === ApprovalTransition::Submit ? [] : $this->lockTasks($entries);
            $actorId = (int) $actor->getAuthIdentifier();

            $reviewable = array_map(fn (Task $task): bool => $this->access->mayReview($actor, $transition->capability(), $task), $tasks);

            foreach ($entries as $entry) {
                $this->authorizeEntry($actor, $transition, $entry, $reviewable, $actorId);

                $status = $entry->getAttribute('status');
                if (! $status instanceof EntryStatus || ! $transition->accepts($status)) {
                    throw ValidationException::withMessages(['entries' => (string) __('timesheet::approval.state')]);
                }
            }

            // Every entry gets the same values, so they are written with one update and one audit insert.
            $now = $this->clock->now();
            $changes = ['updated_at' => $now] + match ($transition) {
                ApprovalTransition::Submit => [
                    'status' => EntryStatus::Submitted, 'submitted_at' => $now,
                    'approved_by' => null, 'approved_at' => null, 'returned_reason' => null,
                ],
                ApprovalTransition::Approve => [
                    'status' => EntryStatus::Approved, 'approved_by' => $actorId, 'approved_at' => $now,
                    'returned_reason' => null,
                ],
                ApprovalTransition::Return, ApprovalTransition::Reopen => [
                    'status' => EntryStatus::Returned, 'approved_by' => null, 'approved_at' => null,
                    'returned_reason' => $reason,
                ],
            };
            TimeEntry::query()->whereKey($ids)->update((new TimeEntry)->forceFill($changes)->getAttributes());
            $this->audit->recordMany($actor, $entries, $transition->value, $reason);

            foreach ($entries as $entry) {
                $entry->forceFill($changes)->syncOriginal();

                $id = (int) $entry->getKey();
                event(match ($transition) {
                    ApprovalTransition::Submit => new TimeEntrySubmitted($id),
                    ApprovalTransition::Approve => new TimeEntryApproved($id),
                    ApprovalTransition::Return => new TimeEntryReturned($id),
                    ApprovalTransition::Reopen => new TimeEntryReopened($id),
                });
            }

            return $entries;
        }, 3);
    }

    /** @param Collection<int, TimeEntry> $entries
     * @return array<int, Task>
     */
    private function lockTasks(Collection $entries): array
    {
        $ids = array_unique($entries->pluck('task_id')->map(intval(...))->all());
        sort($ids);

        $tasks = [];
        foreach ($ids as $id) {
            $tasks[$id] = $this->recording->lockTask($id);
        }

        return $tasks;
    }

    /** @param array<int, bool> $reviewable Task id => whether the actor may review it. */
    private function authorizeEntry(
        Authenticatable $actor,
        ApprovalTransition $transition,
        TimeEntry $entry,
        array $reviewable,
        int $actorId,
    ): void {
        $owns = (int) $entry->getAttribute('user_id') === $actorId;
        if ($transition === ApprovalTransition::Submit) {
            if (! $owns || ! $this->access->allows($actor, Capability::Record)) {
                throw new AuthorizationException;
            }

            return;
        }

        if (($owns && $transition !== ApprovalTransition::Reopen)
            || ! $reviewable[(int) $entry->getAttribute('task_id')]) {
            throw new AuthorizationException;
        }
    }
}
