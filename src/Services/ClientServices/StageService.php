<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DelayReason;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Models\Services\StageDateChange;
use Mebron\Timesheet\Services\AuditLog;
use Mebron\Timesheet\Services\WriteRateLimiter;
use Mebron\Timesheet\Support\Services\DelayEvaluator;
use Mebron\Timesheet\Support\Services\OrgToday;

final readonly class StageService
{
    private const int MIN_EXPLANATION = 10;

    public function __construct(
        private ServiceAccess $access,
        private AuditLog $audit,
        private WriteRateLimiter $rateLimiter,
        private Clock $clock,
        private DelayEvaluator $delays,
    ) {}

    public function update(
        Authenticatable $actor,
        int $stageId,
        StageStatus $status,
        ?CarbonImmutable $actualDate,
        ?DelayReason $reason,
        ?string $explanation,
    ): CycleStage {
        $this->authorizeStage($actor, $stageId);
        $this->rateLimiter->consume($actor);

        return DB::transaction(function () use ($actor, $stageId, $status, $actualDate, $reason, $explanation): CycleStage {
            $stage = CycleStage::query()->lockForUpdate()->findOrFail($stageId);
            $this->assertOpen($stage->cycle()->lockForUpdate()->firstOrFail());

            $today = $this->today();
            $actual = $actualDate?->startOfDay();
            $explanation = $explanation === null ? null : trim($explanation);

            if ($status === StageStatus::Done && $actual === null) {
                throw ValidationException::withMessages(['actual_date' => 'An actual date is required to mark a stage done.']);
            }

            $actualDay = $actual?->toDateString();
            $oldActual = $stage->getAttribute('actual_date')?->toDateString();
            $previousDay = $this->neighbourActual($stage, false);
            $nextDay = $this->neighbourActual($stage, true);

            if ($actualDay !== null) {
                if ($actualDay > $today->toDateString()) {
                    throw ValidationException::withMessages(['actual_date' => 'The actual date cannot be in the future.']);
                }

                if ($previousDay !== null && $actualDay < $previousDay) {
                    throw ValidationException::withMessages(['actual_date' => 'The actual date cannot be earlier than the previous stage.']);
                }

                if ($nextDay !== null && $actualDay > $nextDay) {
                    throw ValidationException::withMessages(['actual_date' => 'The actual date cannot be later than a following stage.']);
                }
            } elseif ($oldActual !== null && $nextDay !== null) {
                throw ValidationException::withMessages(['actual_date' => 'The actual date cannot be cleared while a following stage has one.']);
            }

            $planned = $stage->getAttribute('planned_date');
            $delayed = $this->delays->isDelayed($planned, $actual, $today);

            if ($delayed) {
                if ($reason === null) {
                    throw ValidationException::withMessages(['delay_reason' => 'A delay reason is required.']);
                }

                if (mb_strlen((string) $explanation) < self::MIN_EXPLANATION) {
                    throw ValidationException::withMessages(['delay_explanation' => 'Explain the delay in at least '.self::MIN_EXPLANATION.' characters.']);
                }
            }

            $newStatus = $delayed && $status !== StageStatus::Done ? StageStatus::Delayed : $status;

            $oldReason = $stage->getAttribute('delay_reason');
            $oldExplanation = $stage->getAttribute('delay_explanation');

            $stage->forceFill([
                'status' => $newStatus,
                'actual_date' => $actual?->toDateString(),
                'delay_reason' => $delayed ? $reason : null,
                'delay_explanation' => $delayed ? $explanation : null,
            ])->save();

            if ($oldActual !== $actual?->toDateString()) {
                $this->recordChange($stage, 'actual_date', $oldActual, $actualDay, $delayed ? $explanation : null, $delayed ? $reason : null, $actor);
            } elseif ($delayed && ($oldReason !== $reason || $oldExplanation !== $explanation)) {
                $this->recordChange($stage, 'delay', $oldReason?->value, $reason->value, $explanation, $reason, $actor);
            }

            $this->audit->record($actor, $stage, 'updated', $delayed ? $explanation : null, [
                'status' => $newStatus->value,
                'progress' => $status->value,
                'actual_date' => $actual?->toDateString(),
                'delay_reason' => $delayed ? $reason->value : null,
            ]);

            return $stage->refresh();
        }, 3);
    }

    /** Setting dates is an admin task; staff only record progress through `update()`. */
    public function changePlannedDate(Authenticatable $actor, int $stageId, CarbonImmutable $date, string $reason): void
    {
        $this->access->authorizeManage($actor);
        $reason = $this->requireReason($reason);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $stageId, $date, $reason): void {
            $stage = CycleStage::query()->lockForUpdate()->findOrFail($stageId);
            $this->assertOpen($stage->cycle()->lockForUpdate()->firstOrFail());

            $old = $stage->getAttribute('planned_date')?->toDateString();
            $new = $date->startOfDay()->toDateString();

            if ($old === $new) {
                throw ValidationException::withMessages(['date' => 'The planned date is unchanged.']);
            }

            $stage->forceFill(['planned_date' => $new] + $this->clearedDelay($stage, $date))->save();
            $this->recordChange($stage, 'planned_date', $old, $new, $reason, null, $actor);
            $this->audit->record($actor, $stage, 'planned_date_changed', $reason, ['old' => $old, 'new' => $new]);
        }, 3);
    }

    /**
     * The history table is keyed by stage, so a due-date change is recorded against the cycle's
     * filing stage (the stage the due date governs), falling back to its last stage.
     */
    public function changeDueDate(Authenticatable $actor, int $cycleId, CarbonImmutable $date, string $reason): void
    {
        $this->access->authorizeManage($actor);
        $reason = $this->requireReason($reason);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $cycleId, $date, $reason): void {
            $cycle = ServiceCycle::query()->lockForUpdate()->findOrFail($cycleId);
            $this->assertOpen($cycle);

            $old = $cycle->getAttribute('due_date')->toDateString();
            $new = $date->startOfDay()->toDateString();

            if ($old === $new) {
                throw ValidationException::withMessages(['date' => 'The due date is unchanged.']);
            }

            $anchor = CycleStage::query()->where('cycle_id', $cycleId)->where('is_filing', true)->orderByDesc('position')->first()
                ?? CycleStage::query()->where('cycle_id', $cycleId)->orderByDesc('position')->first()
                ?? throw new DomainException('cycle_has_no_stages');

            $cycle->forceFill(['due_date' => $new])->save();
            $this->recordChange($anchor, 'due_date', $old, $new, $reason, null, $actor);
            $this->audit->record($actor, $cycle, 'due_date_changed', $reason, ['old' => $old, 'new' => $new]);
        }, 3);
    }

    public function addStage(Authenticatable $actor, int $cycleId, string $name, ?CarbonImmutable $planned, int $afterPosition): CycleStage
    {
        $this->access->authorizeManage($actor);
        $this->rateLimiter->consume($actor);

        $name = trim($name);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'A stage name is required.']);
        }

        return DB::transaction(function () use ($actor, $cycleId, $name, $planned, $afterPosition): CycleStage {
            $cycle = ServiceCycle::query()->lockForUpdate()->findOrFail($cycleId);
            $this->assertOpen($cycle);

            CycleStage::query()->where('cycle_id', $cycleId)->where('position', '>', $afterPosition)->increment('position');

            $date = $planned?->startOfDay()->toDateString();
            $stage = new CycleStage;
            $stage->forceFill([
                'cycle_id' => $cycleId,
                'name' => $name,
                'position' => $afterPosition + 1,
                'is_filing' => false,
                'planned_date' => $date,
                'original_planned_date' => $date,
                'status' => StageStatus::Pending,
            ])->save();

            $this->audit->record($actor, $stage, 'created', null, ['cycle_id' => $cycleId, 'name' => $name]);

            return $stage->refresh();
        }, 3);
    }

    /** Flags unfinished stages of open cycles whose plan has passed. No reason is required here. */
    public function markOverdueDelayed(CarbonImmutable $today): int
    {
        return CycleStage::query()
            ->whereNotNull('planned_date')
            ->where('planned_date', '<', $today->startOfDay()->toDateString())
            ->whereNull('actual_date')
            ->whereNotIn('status', [StageStatus::Done->value, StageStatus::Delayed->value])
            ->whereIn('cycle_id', ServiceCycle::query()->where('status', CycleStatus::Open->value)->select('id'))
            ->update(['status' => StageStatus::Delayed->value]);
    }

    /**
     * A new plan that is no longer missed ends the delay: the stage returns to the progress last recorded
     * for it. The reason given for the old plan stays in the stage history.
     *
     * @return array<string, string|null>
     */
    private function clearedDelay(CycleStage $stage, CarbonImmutable $planned): array
    {
        if ($stage->getAttribute('status') !== StageStatus::Delayed
            || $this->delays->isDelayed($planned->startOfDay(), $stage->getAttribute('actual_date'), $this->today())) {
            return [];
        }

        $update = AuditEvent::query()->where('subject_type', class_basename($stage))->where('subject_id', $stage->getKey())
            ->where('event', 'updated')->orderByDesc('id')->first();
        $metadata = $update?->getAttribute('metadata');
        $progress = is_array($metadata) ? StageStatus::tryFrom((string) ($metadata['progress'] ?? $metadata['status'] ?? '')) : null;

        return [
            'status' => match (true) {
                $update === null => StageStatus::Pending->value,
                $progress === null, $progress === StageStatus::Delayed, $progress === StageStatus::Done => StageStatus::InProgress->value,
                default => $progress->value,
            },
            'delay_reason' => null,
            'delay_explanation' => null,
        ];
    }

    private function authorizeStage(Authenticatable $actor, int $stageId): void
    {
        $stage = CycleStage::query()->findOrFail($stageId);
        $this->access->authorizeWork($actor, $stage->cycle()->firstOrFail()->service()->firstOrFail());
    }

    private function assertOpen(ServiceCycle $cycle): void
    {
        if ($cycle->getAttribute('status') !== CycleStatus::Open) {
            throw new DomainException('cycle_not_open');
        }
    }

    private function neighbourActual(CycleStage $stage, bool $after): ?string
    {
        $query = CycleStage::query()
            ->where('cycle_id', $stage->getAttribute('cycle_id'))
            ->whereNotNull('actual_date');

        $found = $after
            ? $query->where('position', '>', $stage->getAttribute('position'))->orderBy('position')->first()
            : $query->where('position', '<', $stage->getAttribute('position'))->orderByDesc('position')->first();

        return $found?->getAttribute('actual_date')?->toDateString();
    }

    private function requireReason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required.']);
        }

        return $reason;
    }

    private function today(): CarbonImmutable
    {
        return OrgToday::from($this->clock);
    }

    private function recordChange(CycleStage $stage, string $field, ?string $old, ?string $new, ?string $reason, ?DelayReason $delay, Authenticatable $actor): void
    {
        $change = new StageDateChange;
        $change->forceFill([
            'stage_id' => $stage->getKey(),
            'field' => $field,
            'old_value' => $old,
            'new_value' => $new,
            'reason' => $reason,
            'delay_reason' => $delay,
            'actor_id' => $actor->getAuthIdentifier(),
            'created_at' => $this->clock->now(),
        ])->save();
    }
}
