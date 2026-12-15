<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Defaults;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Contracts\Services\ProvidesNotificationUrls;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\PublishedFile;

/** Stores files on the services disk and records each as a row; the row id is the reference. */
final readonly class LocalDeliverablePublisher implements DeliverablePublisher, ProvidesNotificationUrls
{
    private const int PAGE_LINK_TTL_MINUTES = 15;

    private const int DEFAULT_NOTIFICATION_LINK_TTL_MINUTES = 10080;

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

    /** For links rendered in a page: short-lived, generated on each render. */
    public function url(string $reference): ?string
    {
        return $this->signedUrl($reference, self::PAGE_LINK_TTL_MINUTES);
    }

    /** For links stored in notifications and mail, which may be opened later; the route still checks auth and access. */
    public function notificationUrl(string $reference): ?string
    {
        $ttl = $this->config->get('timesheet.services.notification_link_ttl_minutes', self::DEFAULT_NOTIFICATION_LINK_TTL_MINUTES);

        return $this->signedUrl($reference, is_int($ttl) && $ttl > 0 ? $ttl : self::DEFAULT_NOTIFICATION_LINK_TTL_MINUTES);
    }

    private function signedUrl(string $reference, int $minutes): ?string
    {
        if (! ctype_digit($reference) || ! PublishedFile::query()->whereKey((int) $reference)->exists()) {
            return null;
        }

        return URL::temporarySignedRoute(
            'timesheet.services.file',
            now()->addMinutes($minutes),
            ['kind' => 'deliverable', 'id' => $reference],
        );
    }
}
