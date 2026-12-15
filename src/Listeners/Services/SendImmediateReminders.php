<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Listeners\Services;

use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Contracts\Services\ProvidesNotificationUrls;
use Mebron\Timesheet\Enums\Services\DeliverableKind;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Events\Services\ClosureRequested;
use Mebron\Timesheet\Events\Services\DeliverablePublished;
use Mebron\Timesheet\Events\Services\DocumentsRequested;
use Mebron\Timesheet\Events\Services\DraftPublished;
use Mebron\Timesheet\Events\Services\ServiceAssigned;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleDeliverable;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\Reminders\Reminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderDispatcher;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;
use Mebron\Timesheet\Services\ClientServices\ServiceAccess;
use Mebron\Timesheet\Support\Services\OrgToday;

/** Sends the event-driven reminders; each is logged for today so the daily run never repeats it. */
final readonly class SendImmediateReminders
{
    public function __construct(
        private ReminderDispatcher $dispatcher,
        private ServiceAccess $access,
        private DeliverablePublisher $publisher,
        private Clock $clock,
    ) {}

    public function handle(ServiceAssigned|ClosureRequested|DocumentsRequested|DraftPublished|DeliverablePublished $event): void
    {
        $reminder = match (true) {
            $event instanceof ServiceAssigned => $this->serviceAssigned($event),
            $event instanceof ClosureRequested => $this->closureRequested($event),
            $event instanceof DocumentsRequested => $this->documentsRequested($event),
            $event instanceof DraftPublished => $this->deliverable($event->deliverableId, DeliverableKind::Draft, ReminderType::ClientApprovalPending),
            $event instanceof DeliverablePublished => $this->deliverable($event->deliverableId, DeliverableKind::Deliverable, ReminderType::ClientFiled),
        };

        if ($reminder !== null) {
            $this->dispatcher->send($reminder, OrgToday::from($this->clock));
        }
    }

    private function serviceAssigned(ServiceAssigned $event): ?Reminder
    {
        $service = ClientService::query()->with(['client', 'assignee'])->find($event->serviceId);

        // Recipient is the current assignee, so a superseded assignment event notifies nobody stale.
        if ($service === null || (string) $service->getAttribute('assigned_user_id') !== (string) $event->assigneeId) {
            return null;
        }

        return Reminder::make(ReminderType::ServiceAssigned, $service, [$service->assignee], Reminder::serviceParams($service));
    }

    private function closureRequested(ClosureRequested $event): ?Reminder
    {
        $cycle = ServiceCycle::query()->with('service.client')->find($event->cycleId);

        return $cycle === null ? null
            : Reminder::make(ReminderType::ClosureRequested, $cycle, array_values($this->access->admins()->all()), Reminder::cycleParams($cycle));
    }

    private function documentsRequested(DocumentsRequested $event): ?Reminder
    {
        $requests = DocumentRequest::query()->whereKey($event->requestIds)
            ->where('cycle_id', $event->cycleId)
            ->where('status', DocumentRequestStatus::Requested->value)
            ->orderBy('id')->get();
        $first = $requests->first();
        $cycle = ServiceCycle::query()->with('service.client')->find($event->cycleId);
        $client = $cycle?->service?->client;

        if ($first === null || $cycle === null || $client === null) {
            return null;
        }

        // The batch's first request is the subject, so each batch is its own notification.
        return Reminder::make(ReminderType::ClientDocumentsRequested, $first, [$client->contact()], Reminder::cycleParams($cycle) + [
            'documents' => Reminder::list(array_values($requests->map(fn (DocumentRequest $request): string => (string) $request->getAttribute('label'))->all())),
        ]);
    }

    private function deliverable(int $deliverableId, DeliverableKind $kind, ReminderType $type): ?Reminder
    {
        $deliverable = CycleDeliverable::query()->with('cycle.service.client')->find($deliverableId);
        $cycle = $deliverable?->cycle;
        $client = $cycle?->service?->client;

        if ($deliverable === null || $cycle === null || $client === null || $deliverable->getAttribute('kind') !== $kind) {
            return null;
        }

        $label = (string) $deliverable->getAttribute('label');
        $url = $type === ReminderType::ClientFiled ? $this->notificationUrl((string) $deliverable->getAttribute('host_reference')) : null;

        return Reminder::make($type, $deliverable, [$client->contact()], Reminder::cycleParams($cycle) + ['draft' => $label, 'deliverable' => $label], $url);
    }

    /** Notification links may be opened days later, so prefer the publisher's long-lived link when it offers one. */
    private function notificationUrl(string $reference): ?string
    {
        return $this->publisher instanceof ProvidesNotificationUrls
            ? $this->publisher->notificationUrl($reference)
            : $this->publisher->url($reference);
    }
}
