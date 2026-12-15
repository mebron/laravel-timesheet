<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders\Triggers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\Reminders\Reminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderSettings;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderTrigger;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;

/**
 * Open document requests, every N days after they were requested → client contact. Day 0 is sent
 * by the DocumentsRequested listener. One reminder per cycle lists every request still open.
 */
final readonly class ClientDocumentsRequested implements ReminderTrigger
{
    public function __construct(private ReminderSettings $settings) {}

    public function collect(CarbonImmutable $today): iterable
    {
        $cycles = ServiceCycle::query()
            ->with(['service.template', 'service.client'])
            ->where('status', CycleStatus::Open->value)
            ->whereHas('documentRequests', fn (Builder $requests) => $requests->where('status', DocumentRequestStatus::Requested->value))
            ->lazyById(200);

        foreach ($cycles as $cycle) {
            $service = $cycle->service;
            $client = $service?->client;

            if ($service === null || $client === null) {
                continue;
            }

            $every = $this->settings->every($service, 'client_documents_requested_every');
            $requests = DocumentRequest::query()->where('cycle_id', $cycle->getKey())
                ->where('status', DocumentRequestStatus::Requested->value)->orderBy('id')->get();

            $due = $requests->contains(function (DocumentRequest $request) use ($today, $every): bool {
                $requestedAt = ReminderSettings::date($request, 'requested_at');
                $days = $requestedAt === null ? 0 : ReminderSettings::daysBetween($this->settings->orgDate($requestedAt), $today);

                return $days > 0 && $days % $every === 0;
            });

            if ($due) {
                $labels = array_values($requests->map(fn (DocumentRequest $request): string => (string) $request->getAttribute('label'))->all());

                yield Reminder::make(ReminderType::ClientDocumentsRequested, $cycle, [$client->contact()], Reminder::cycleParams($cycle) + [
                    'documents' => Reminder::list($labels),
                ]);
            }
        }
    }
}
