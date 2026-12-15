<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Defaults;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\PublishedFile;

/** Stores files on the services disk and records each as a row; the row id is the reference. */
final readonly class LocalDeliverablePublisher implements DeliverablePublisher
{
    public function __construct(private Repository $config) {}

    public function publish(Client $client, UploadedFile $file, string $label, bool $visibleToClient, Authenticatable $actor): string
    {
        $disk = $this->config->get('timesheet.services.storage_disk', 'local');
        $disk = is_string($disk) ? $disk : 'local';
        $path = $file->store('timesheet/clients/'.$client->getKey().'/deliverables', $disk);

        if ($path === false) {
            throw new InvalidArgumentException('The deliverable could not be stored.');
        }

        $published = new PublishedFile;
        $published->forceFill([
            'client_id' => $client->getKey(),
            'disk' => $disk,
            'path' => $path,
            'label' => $label,
            'visible_to_client' => $visibleToClient,
        ])->save();

        return (string) $published->getKey();
    }

    public function url(string $reference): ?string
    {
        if (! ctype_digit($reference) || ! PublishedFile::query()->whereKey((int) $reference)->exists()) {
            return null;
        }

        return URL::temporarySignedRoute(
            'timesheet.services.file',
            now()->addMinutes(15),
            ['kind' => 'deliverable', 'id' => $reference],
        );
    }
}
