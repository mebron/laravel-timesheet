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
use Mebron\Timesheet\Services\ClientServices\ServiceAccess;

/** Unclosed cycle past its due date: the day after, then every N days → staff + admins. */
final readonly class DueMissed implements ReminderTrigger
{
    public function __construct(private ReminderSettings $settings, private ServiceAccess $access) {}

    public function collect(CarbonImmutable $today): iterable
    {
        $admins = null;

        $cycles = ServiceCycle::query()
            ->with(['service.template', 'service.client', 'service.assignee'])
            ->whereIn('status', [CycleStatus::Open->value, CycleStatus::ClosureRequested->value])
            ->where('due_date', '<', $today->toDateString())
            ->lazyById(200);

        foreach ($cycles as $cycle) {
            $service = $cycle->service;
            $due = ReminderSettings::date($cycle, 'due_date');

            if ($service === null || $due === null) {
                continue;
            }

            $overdue = ReminderSettings::daysBetween($due, $today);

            if ($overdue < 1 || ($overdue - 1) % $this->settings->every($service, 'due_missed_repeat_days') !== 0) {
                continue;
            }

            $admins ??= $this->access->admins()->all();

            yield Reminder::make(ReminderType::DueMissed, $cycle, [$service->assignee, ...array_values($admins)], Reminder::cycleParams($cycle) + ['days' => $overdue]);
        }
    }
}
