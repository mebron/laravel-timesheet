<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders\Triggers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ReminderLog;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\Reminders\Reminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderSettings;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderTrigger;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;

/**
 * Open document requests → client contact: one grouped reminder per client listing the open requests of
 * all its open cycles, per service. Day 0 is sent per batch by the DocumentsRequested listener. The count
 * starts from the client's oldest open request, and any notice or reminder of this type sent to the
 * contact within the last N days (both are logged) holds the next one back. The client is the log
 * subject, so a rerun the same day does not resend. N is the shortest interval among the client's services.
 */
final readonly class ClientDocumentsRequested implements ReminderTrigger
{
    public function __construct(private ReminderSettings $settings) {}

    public function collect(CarbonImmutable $today): iterable
    {
        $clientIds = ClientService::query()
            ->whereHas('cycles', fn (Builder $cycles) => $cycles->where('status', CycleStatus::Open->value)
                ->whereHas('documentRequests', fn (Builder $requests) => $requests->where('status', DocumentRequestStatus::Requested->value)))
            ->distinct()->orderBy('client_id')->pluck('client_id');

        foreach ($clientIds as $clientId) {
            $client = Client::query()->whereKey($clientId)->first();
            $contact = $client?->contact();

            if ($client === null || ! $contact instanceof Model) {
                continue;
            }

            $cycles = ServiceCycle::query()
                ->with(['service.template', 'documentRequests' => fn ($requests) => $requests
                    ->where('status', DocumentRequestStatus::Requested->value)->orderBy('id')])
                ->where('status', CycleStatus::Open->value)
                ->whereHas('service', fn (Builder $services) => $services->where('client_id', $clientId))
                ->whereHas('documentRequests', fn (Builder $requests) => $requests->where('status', DocumentRequestStatus::Requested->value))
                ->orderBy('client_service_id')->orderBy('period_start')->get();

            $every = null;
            $oldest = null;
            $lines = [];

            foreach ($cycles as $cycle) {
                $service = $cycle->service;

                if ($service === null) {
                    continue;
                }

                $interval = $this->settings->every($service, 'client_documents_requested_every');
                $every = $every === null ? $interval : min($every, $interval);

                foreach ($cycle->documentRequests as $request) {
                    $requestedAt = ReminderSettings::date($request, 'requested_at');
                    $oldest = $requestedAt !== null && ($oldest === null || $requestedAt->lessThan($oldest)) ? $requestedAt : $oldest;
                }

                $labels = array_values($cycle->documentRequests->map(fn (DocumentRequest $request): string => (string) $request->getAttribute('label'))->all());
                $lines[] = $service->getAttribute('name').' ('.$cycle->getAttribute('period_label').'): '.Reminder::list($labels);
            }

            if ($every === null || $oldest === null) {
                continue;
            }

            $waited = ReminderSettings::daysBetween($this->settings->orgDate($oldest), $today);

            if ($waited < $every || $this->contactedWithin($contact->getAuthIdentifier(), (int) $client->getKey(), $today, $every)) {
                continue;
            }

            $params = ['client' => (string) $client->getAttribute('name'), 'documents' => implode('; ', $lines)];

            yield new Reminder(
                ReminderType::ClientDocumentsRequested,
                $client,
                [$contact],
                Reminder::translate('reminders.client_documents_requested_grouped.title', $params),
                Reminder::translate('reminders.client_documents_requested_grouped.body', $params),
            );
        }
    }

    /** Whether the contact got a document notice or reminder about this client in the last $every days (today included). */
    private function contactedWithin(mixed $recipientId, int $clientId, CarbonImmutable $today, int $every): bool
    {
        return ReminderLog::query()
            ->where('reminder_type', ReminderType::ClientDocumentsRequested->value)
            ->where('recipient_id', $recipientId)
            ->where(fn (Builder $subject) => $subject
                ->where(fn (Builder $grouped) => $grouped->where('subject_type', class_basename(Client::class))->where('subject_id', $clientId))
                // The immediate notice is logged against the first document request of its batch.
                ->orWhere(fn (Builder $batch) => $batch->where('subject_type', class_basename(DocumentRequest::class))
                    ->whereIn('subject_id', DocumentRequest::query()->select('id')
                        ->whereHas('cycle.service', fn (Builder $services) => $services->where('client_id', $clientId)))))
            ->where('sent_on', '>', $today->subDays($every)->toDateString())
            ->where('sent_on', '<=', $today->toDateString())
            ->exists();
    }
}
