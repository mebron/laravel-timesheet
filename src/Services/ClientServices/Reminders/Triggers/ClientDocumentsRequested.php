<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders\Triggers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ReminderLog;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\Reminders\Reminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderSettings;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderTrigger;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;

/**
 * Open document requests → client contact, at most once per client every N days. Day 0 is sent by the
 * DocumentsRequested listener; the count starts from the oldest open request, and any notice or reminder
 * of this type sent to the contact within the last N days (both are logged) holds the next one back, so
 * requests raised on different days do not each start their own schedule. One reminder lists a cycle's
 * open requests.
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
        $remindedClients = [];

        foreach ($cycles as $cycle) {
            $service = $cycle->service;
            $client = $service?->client;
            $contact = $client?->contact();

            if ($service === null || $client === null || $contact === null || isset($remindedClients[(string) $client->getKey()])) {
                continue;
            }

            $every = $this->settings->every($service, 'client_documents_requested_every');
            $requests = DocumentRequest::query()->where('cycle_id', $cycle->getKey())
                ->where('status', DocumentRequestStatus::Requested->value)->orderBy('id')->get();
            $oldest = $requests->map(fn (DocumentRequest $request): ?CarbonImmutable => ReminderSettings::date($request, 'requested_at'))
                ->filter()->sort()->first();
            $waited = $oldest === null ? 0 : ReminderSettings::daysBetween($this->settings->orgDate($oldest), $today);

            if ($waited < $every || $this->contactedWithin($contact->getAuthIdentifier(), $today, $every)) {
                continue;
            }

            $remindedClients[(string) $client->getKey()] = true;
            $labels = array_values($requests->map(fn (DocumentRequest $request): string => (string) $request->getAttribute('label'))->all());

            yield Reminder::make(ReminderType::ClientDocumentsRequested, $cycle, [$contact], Reminder::cycleParams($cycle) + [
                'documents' => Reminder::list($labels),
            ]);
        }
    }

    /** Whether the contact got a document notice or reminder in the last $every days (today included). */
    private function contactedWithin(mixed $recipientId, CarbonImmutable $today, int $every): bool
    {
        return ReminderLog::query()
            ->where('reminder_type', ReminderType::ClientDocumentsRequested->value)
            ->where('recipient_id', $recipientId)
            ->where('sent_on', '>', $today->subDays($every)->toDateString())
            ->where('sent_on', '<=', $today->toDateString())
            ->exists();
    }
}
