<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders\Triggers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DeliverableKind;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\Services\CycleDeliverable;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\Reminders\Reminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderSettings;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderTrigger;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;

/**
 * Latest draft on an open cycle whose approval stage is not done, every N days after the draft
 * → client contact. Day 0 is sent by the DraftPublished listener.
 */
final readonly class ClientApprovalPending implements ReminderTrigger
{
    public function __construct(private ReminderSettings $settings) {}

    public function collect(CarbonImmutable $today): iterable
    {
        $cycles = ServiceCycle::query()
            ->with(['service.template', 'service.client'])
            ->where('status', CycleStatus::Open->value)
            ->whereHas('stages', fn (Builder $stages) => $stages
                ->where('awaits_client', AwaitsClient::Approval->value)
                ->where('status', '!=', StageStatus::Done->value))
            ->whereHas('deliverables', fn (Builder $files) => $files->where('kind', DeliverableKind::Draft->value))
            ->lazyById(200);

        foreach ($cycles as $cycle) {
            $service = $cycle->service;
            $client = $service?->client;
            $draft = CycleDeliverable::query()->where('cycle_id', $cycle->getKey())
                ->where('kind', DeliverableKind::Draft->value)->orderByDesc('id')->first();
            $createdAt = $draft === null ? null : ReminderSettings::date($draft, 'created_at');

            if ($service === null || $client === null || $draft === null || $createdAt === null) {
                continue;
            }

            $days = ReminderSettings::daysBetween($this->settings->orgDate($createdAt), $today);

            if ($days > 0 && $days % $this->settings->every($service, 'client_approval_pending_every') === 0) {
                yield Reminder::make(ReminderType::ClientApprovalPending, $draft, [$client->contact()], Reminder::cycleParams($cycle) + [
                    'draft' => (string) $draft->getAttribute('label'),
                ]);
            }
        }
    }
}
