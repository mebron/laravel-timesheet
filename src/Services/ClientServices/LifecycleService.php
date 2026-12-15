<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices;

use DomainException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DeliverableKind;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Events\Services\ClosureRequested;
use Mebron\Timesheet\Events\Services\ServiceAssigned;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleNote;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Models\TimerSession;
use Mebron\Timesheet\Services\AuditLog;
use Mebron\Timesheet\Services\MasterDataService;
use Mebron\Timesheet\Services\RoleSettingsService;
use Mebron\Timesheet\Services\WriteRateLimiter;

final readonly class LifecycleService
{
    private const int MIN_REASON = 3;

    public function __construct(
        private ServiceAccess $access,
        private AuditLog $audit,
        private WriteRateLimiter $rateLimiter,
        private Clock $clock,
        private MasterDataService $masterData,
        private RoleSettingsService $roleSettings,
    ) {}

    public function requestClosure(Authenticatable $actor, int $cycleId): void
    {
        $this->access->authorizeWork($actor, ServiceCycle::query()->findOrFail($cycleId)->service()->firstOrFail());
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $cycleId): void {
            $cycle = ServiceCycle::query()->whereKey($cycleId)->lockForUpdate()->firstOrFail();

            if ($cycle->getAttribute('status') !== CycleStatus::Open) {
                throw new DomainException('cycle_not_open');
            }

            $cycle->forceFill([
                'status' => CycleStatus::ClosureRequested,
                'closure_requested_by' => $actor->getAuthIdentifier(),
                'closure_requested_at' => $this->clock->now(),
            ])->save();

            $this->audit->record($actor, $cycle, 'closure_requested');
            event(new ClosureRequested($cycleId));
        }, 3);
    }

    public function approveClosure(Authenticatable $actor, int $cycleId): void
    {
        $this->access->authorizeManage($actor);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $cycleId): void {
            $cycle = ServiceCycle::query()->whereKey($cycleId)->lockForUpdate()->firstOrFail();
            $this->assertClosureRequested($cycle);

            $filed = $cycle->stages()->where('is_filing', true)->whereNotNull('actual_date')->exists();
            $delivered = $cycle->deliverables()->where('kind', DeliverableKind::Deliverable->value)->exists();

            if (! $filed || ! $delivered) {
                throw new DomainException('closure_requirements');
            }

            $cycle->forceFill([
                'status' => CycleStatus::Closed,
                'closed_by' => $actor->getAuthIdentifier(),
                'closed_at' => $this->clock->now(),
            ])->save();
            $this->audit->record($actor, $cycle, 'closed');

            $service = ClientService::query()->whereKey($cycle->getAttribute('client_service_id'))->lockForUpdate()->firstOrFail();

            if ($service->getAttribute('frequency') === Frequency::OneOff && $service->getAttribute('status') === ServiceStatus::Active) {
                $service->forceFill(['status' => ServiceStatus::Completed])->save();
                $this->audit->record($actor, $service, 'completed');
            }
        }, 3);
    }

    public function rejectClosure(Authenticatable $actor, int $cycleId, string $reason): void
    {
        $this->access->authorizeManage($actor);
        $reason = $this->requireReason($reason);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $cycleId, $reason): void {
            $cycle = ServiceCycle::query()->whereKey($cycleId)->lockForUpdate()->firstOrFail();
            $this->assertClosureRequested($cycle);

            $cycle->forceFill([
                'status' => CycleStatus::Open,
                'closure_requested_by' => null,
                'closure_requested_at' => null,
            ])->save();

            $this->internalNote($actor, $cycleId, 'Closure rejected: '.$reason);
            $this->audit->record($actor, $cycle, 'closure_rejected', $reason);
        }, 3);
    }

    public function reassign(Authenticatable $actor, int $serviceId, int $assigneeId, ?int $reviewerId): void
    {
        $this->access->authorizeManage($actor);

        if ($reviewerId === $assigneeId) {
            throw ValidationException::withMessages(['reviewer_user_id' => 'The reviewer must differ from the assignee.']);
        }

        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $serviceId, $assigneeId, $reviewerId): void {
            $service = ClientService::query()->whereKey($serviceId)->lockForUpdate()->firstOrFail();

            if ($service->getAttribute('status') !== ServiceStatus::Active) {
                throw new DomainException('service_not_active');
            }

            $previousAssignee = $service->getAttribute('assigned_user_id');
            $previousReviewer = $service->getAttribute('reviewer_user_id');

            $assigneeChanged = (string) $previousAssignee !== (string) $assigneeId;

            if (! $assigneeChanged && (string) $previousReviewer === (string) $reviewerId) {
                throw new DomainException('same_assignee');
            }

            $errors = [];

            if (! $this->roleSettings->users(lockSettings: true)->whereKey($assigneeId)->exists()) {
                $errors['assigned_user_id'] = 'The assigned staff member is not eligible.';
            }

            if ($reviewerId !== null && ! $this->roleSettings->users()->whereKey($reviewerId)->exists()) {
                $errors['reviewer_user_id'] = 'The reviewer is not eligible.';
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            // Members are the new pair only; the old assignee's logged time stays untouched.
            $members = $reviewerId === null ? [$assigneeId] : [$assigneeId, $reviewerId];
            $project = Project::query()->whereKey($service->getAttribute('project_id'))->firstOrFail();
            $this->masterData->syncServiceMembers($actor, $project, $members);

            $service->forceFill(['assigned_user_id' => $assigneeId, 'reviewer_user_id' => $reviewerId])->save();

            $this->audit->record($actor, $service, 'reassigned', metadata: [
                'previous_assigned_user_id' => $previousAssignee,
                'previous_reviewer_user_id' => $previousReviewer,
                'assigned_user_id' => $assigneeId,
                'reviewer_user_id' => $reviewerId,
            ]);

            if ($assigneeChanged) {
                event(new ServiceAssigned($serviceId, $assigneeId));
            }
        }, 3);
    }

    public function discontinue(Authenticatable $actor, int $serviceId, string $reason): void
    {
        $this->access->authorizeManage($actor);
        $reason = $this->requireReason($reason);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $serviceId, $reason): void {
            $service = ClientService::query()->whereKey($serviceId)->lockForUpdate()->firstOrFail();

            if ($service->getAttribute('status') !== ServiceStatus::Active) {
                throw new DomainException('service_not_active');
            }

            $now = $this->clock->now();
            $service->forceFill([
                'status' => ServiceStatus::Discontinued,
                'discontinued_reason' => $reason,
                'discontinued_at' => $now,
            ])->save();

            $cycles = ServiceCycle::query()->where('client_service_id', $serviceId)
                ->whereIn('status', [CycleStatus::Open->value, CycleStatus::ClosureRequested->value])
                ->lockForUpdate()->get();

            foreach ($cycles as $cycle) {
                $cycle->forceFill(['status' => CycleStatus::Closed, 'closed_by' => $actor->getAuthIdentifier(), 'closed_at' => $now])->save();
                $this->internalNote($actor, (int) $cycle->getKey(), 'Discontinued: '.$reason);
                $this->audit->record($actor, $cycle, 'closed', $reason, ['discontinued' => true]);
            }

            $this->masterData->archiveServiceProject($actor, Project::query()->whereKey($service->getAttribute('project_id'))->firstOrFail());
            $this->audit->record($actor, $service, 'discontinued', $reason);
        }, 3);
    }

    public function delete(Authenticatable $actor, int $serviceId): void
    {
        $this->access->authorizeManage($actor);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $serviceId): void {
            $service = ClientService::query()->whereKey($serviceId)->lockForUpdate()->firstOrFail();
            $cycleIds = ServiceCycle::query()->where('client_service_id', $serviceId)->lockForUpdate()->pluck('id')->values()->all();
            $project = Project::query()->whereKey($service->getAttribute('project_id'))->firstOrFail();

            if ($this->hasActivity($cycleIds, $project)) {
                throw new DomainException('service_has_activity');
            }

            $stageIds = DB::table('timesheet_cycle_stages')->whereIn('cycle_id', $cycleIds)->pluck('id')->all();
            DB::table('timesheet_stage_date_changes')->whereIn('stage_id', $stageIds)->delete();
            DB::table('timesheet_cycle_stages')->whereIn('cycle_id', $cycleIds)->delete();
            DB::table('timesheet_document_requests')->whereIn('cycle_id', $cycleIds)->delete();
            DB::table('timesheet_service_cycles')->whereIn('id', $cycleIds)->delete();

            $this->audit->record($actor, $service, 'deleted', metadata: ['project_id' => $project->getKey(), 'cycle_count' => count($cycleIds)]);
            $service->delete();

            $this->masterData->deleteServiceProject($actor, $project);
        }, 3);
    }

    /** @param array<int, mixed> $cycleIds */
    private function hasActivity(array $cycleIds, Project $project): bool
    {
        if (DB::table('timesheet_cycle_stages')->whereIn('cycle_id', $cycleIds)->whereNotNull('actual_date')->exists()
            || DB::table('timesheet_cycle_notes')->whereIn('cycle_id', $cycleIds)->exists()
            || DB::table('timesheet_cycle_deliverables')->whereIn('cycle_id', $cycleIds)->exists()
            || DB::table('timesheet_document_requests')->whereIn('cycle_id', $cycleIds)
                ->where('status', DocumentRequestStatus::Received->value)->exists()) {
            return true;
        }

        $taskIds = Task::query()->where('project_id', $project->getKey())->pluck('id')->all();

        return TimeEntry::query()->whereIn('task_id', $taskIds)->exists()
            || TimerSession::query()->whereIn('task_id', $taskIds)->exists();
    }

    private function internalNote(Authenticatable $actor, int $cycleId, string $body): void
    {
        $note = new CycleNote;
        $note->forceFill([
            'cycle_id' => $cycleId,
            'author_id' => $actor->getAuthIdentifier(),
            'body' => $body,
            'share_with_client' => false,
            'created_at' => $this->clock->now(),
        ])->save();

        $this->audit->record($actor, $note, 'created', null, ['cycle_id' => $cycleId, 'share_with_client' => false]);
    }

    private function assertClosureRequested(ServiceCycle $cycle): void
    {
        if ($cycle->getAttribute('status') !== CycleStatus::ClosureRequested) {
            throw new DomainException('cycle_not_closure_requested');
        }
    }

    private function requireReason(string $reason): string
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < self::MIN_REASON) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of at least '.self::MIN_REASON.' characters.']);
        }

        return $reason;
    }
}
