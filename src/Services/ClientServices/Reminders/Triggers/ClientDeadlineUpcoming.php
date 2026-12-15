<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders\Triggers;

use Carbon\CarbonImmutable;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\Reminders\Reminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderSettings;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderTrigger;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;

/** Open cycle due in one of the configured offsets → client contact, listing open document requests. */
final readonly class ClientDeadlineUpcoming implements ReminderTrigger
{
    public function __construct(private ReminderSettings $settings) {}

    public function collect(CarbonImmutable $today): iterable
    {
        $cycles = ServiceCycle::query()
            ->with(['service.template', 'service.client'])
            ->where('status', CycleStatus::Open->value)
            ->where('due_date', '>', $today->toDateString())
            ->lazyById(200);

        foreach ($cycles as $cycle) {
            $service = $cycle->service;
            $client = $service?->client;
            $due = ReminderSettings::date($cycle, 'due_date');

            if ($service === null || $client === null || $due === null) {
                continue;
            }

            $days = ReminderSettings::daysBetween($today, $due);

            if (! in_array($days, $this->settings->offsets($service, 'client_deadline_upcoming'), true)) {
                continue;
            }

            $labels = array_values(DocumentRequest::query()->where('cycle_id', $cycle->getKey())
                ->where('status', DocumentRequestStatus::Requested->value)->orderBy('id')
                ->pluck('label')->map(fn ($label): string => (string) $label)->all());

            yield Reminder::make(ReminderType::ClientDeadlineUpcoming, $cycle, [$client->contact()], Reminder::cycleParams($cycle) + [
                'days' => $days,
                'documents' => Reminder::list($labels),
            ]);
        }
    }
}
