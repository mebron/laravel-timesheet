<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders\Triggers;

use Carbon\CarbonImmutable;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\Reminders\Reminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderSettings;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderTrigger;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;

/** Open cycle due in one of the configured day offsets → assigned staff. */
final readonly class DueApproaching implements ReminderTrigger
{
    public function __construct(private ReminderSettings $settings) {}

    public function collect(CarbonImmutable $today): iterable
    {
        $cycles = ServiceCycle::query()
            ->with(['service.template', 'service.client', 'service.assignee'])
            ->where('status', CycleStatus::Open->value)
            ->where('due_date', '>', $today->toDateString())
            ->lazyById(200);

        foreach ($cycles as $cycle) {
            $service = $cycle->service;
            $due = ReminderSettings::date($cycle, 'due_date');

            if ($service === null || $due === null) {
                continue;
            }

            $days = ReminderSettings::daysBetween($today, $due);

            if (in_array($days, $this->settings->offsets($service, 'due_approaching'), true)) {
                yield Reminder::make(ReminderType::DueApproaching, $cycle, [$service->assignee], Reminder::cycleParams($cycle) + ['days' => $days]);
            }
        }
    }
}
