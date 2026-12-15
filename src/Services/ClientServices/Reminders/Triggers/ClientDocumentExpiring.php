<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders\Triggers;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Services\ClientServices\Reminders\Reminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderSettings;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderTrigger;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;

/**
 * Client documents expiring in one of the configured offsets → client contact. Only clients with an
 * active service and a contact are checked; one reminder per client lists the documents due today.
 */
final readonly class ClientDocumentExpiring implements ReminderTrigger
{
    public function __construct(private ReminderSettings $settings, private DocumentStore $documents) {}

    public function collect(CarbonImmutable $today): iterable
    {
        if (! $this->settings->documentExpiryEnabled()) {
            return;
        }

        $offsets = $this->settings->offsets(null, 'client_document_expiring');

        $clients = Client::query()
            ->whereIn('id', ClientService::query()->where('status', ServiceStatus::Active->value)->select('client_id'))
            ->whereIn('id', DB::table('timesheet_client_contacts')->select('client_id'))
            ->lazyById(200);

        foreach ($clients as $client) {
            $labels = [];

            foreach ($this->documents->forClient($client) as $document) {
                if ($document->expiresOn !== null && in_array(ReminderSettings::daysBetween($today, $document->expiresOn), $offsets, true)) {
                    $labels[] = $document->label.' ('.$document->expiresOn->toDateString().')';
                }
            }

            if ($labels !== []) {
                yield Reminder::make(ReminderType::ClientDocumentExpiring, $client, [$client->contact()], [
                    'client' => (string) $client->getAttribute('name'),
                    'documents' => Reminder::list($labels),
                ]);
            }
        }
    }
}
