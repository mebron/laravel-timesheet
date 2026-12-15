<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders\Triggers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\Reminders\Reminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderSettings;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderTrigger;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;

/**
 * Open cycle waiting on the client (an open document request or an in-progress information stage),
 * every N days counted from the oldest open request → assigned staff.
 */
final readonly class ClientInfoPending implements ReminderTrigger
{
    public function __construct(private ReminderSettings $settings) {}

    public function collect(CarbonImmutable $today): iterable
    {
        $cycles = ServiceCycle::query()
            ->with(['service.template', 'service.client', 'service.assignee'])
            ->where('status', CycleStatus::Open->value)
            ->where(fn (Builder $query) => $query
                ->whereHas('documentRequests', fn (Builder $requests) => $requests->where('status', DocumentRequestStatus::Requested->value))
                ->orWhereHas('stages', fn (Builder $stages) => $this->informationStages($stages)))
            ->lazyById(200);

        foreach ($cycles as $cycle) {
            $service = $cycle->service;
            $since = $this->waitingSince($cycle);

            if ($service === null || $since === null) {
                continue;
            }

            $days = ReminderSettings::daysBetween($this->settings->orgDate($since), $today);

            if ($days > 0 && $days % $this->settings->every($service, 'client_info_pending_every') === 0) {
                yield Reminder::make(ReminderType::ClientInfoPending, $cycle, [$service->assignee], Reminder::cycleParams($cycle) + ['days' => $days]);
            }
        }
    }

    /**
     * The oldest open document request; without one, when the information stage last changed
     * (stages carry no start timestamp, so updated_at is the closest record of it starting).
     */
    private function waitingSince(ServiceCycle $cycle): ?CarbonImmutable
    {
        $request = DocumentRequest::query()->where('cycle_id', $cycle->getKey())
            ->where('status', DocumentRequestStatus::Requested->value)
            ->orderBy('requested_at')->first();

        if ($request !== null) {
            return ReminderSettings::date($request, 'requested_at');
        }

        $stage = $this->informationStages(CycleStage::query()->where('cycle_id', $cycle->getKey()))->orderBy('updated_at')->first();

        return $stage === null ? null : ReminderSettings::date($stage, 'updated_at');
    }

    /**
     * @template TBuilder of Builder<CycleStage>
     *
     * @param  TBuilder  $stages
     * @return TBuilder
     */
    private function informationStages(Builder $stages): Builder
    {
        return $stages->where('awaits_client', AwaitsClient::Information->value)
            ->where('status', StageStatus::InProgress->value);
    }
}
