<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders\Triggers;

use Carbon\CarbonImmutable;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\Reminders\Reminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderSettings;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderTrigger;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;

/** The morning after a stage's planned date, if it has no actual date → assigned staff. */
final readonly class StageStale implements ReminderTrigger
{
    public function collect(CarbonImmutable $today): iterable
    {
        $stages = CycleStage::query()
            ->with(['cycle.service.client', 'cycle.service.assignee'])
            ->whereDate('planned_date', $today->subDay()->toDateString())
            ->whereNull('actual_date')
            ->where('status', '!=', StageStatus::Done->value)
            ->whereIn('cycle_id', ServiceCycle::query()->where('status', CycleStatus::Open->value)->select('id'))
            ->lazyById(200);

        foreach ($stages as $stage) {
            $cycle = $stage->cycle;
            $service = $cycle?->service;

            if ($cycle === null || $service === null) {
                continue;
            }

            yield Reminder::make(ReminderType::StageStale, $stage, [$service->assignee], Reminder::cycleParams($cycle) + [
                'stage' => (string) $stage->getAttribute('name'),
                'date' => (string) ReminderSettings::date($stage, 'planned_date')?->toDateString(),
            ]);
        }
    }
}
