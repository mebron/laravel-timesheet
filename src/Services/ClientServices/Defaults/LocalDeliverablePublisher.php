<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Defaults;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Models\Client;

/**
 * Stores files on the services disk. The returned reference is a self-contained,
 * encrypted (hence tamper-proof) token carrying the client, path, disk and
 * client visibility, so no extra table is needed.
 */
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

        $payload = json_encode(['c' => $client->getKey(), 'p' => $path, 'd' => $disk, 'v' => $visibleToClient], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode(Crypt::encryptString($payload)), '+/', '-_'), '=');
    }

    public function url(string $reference): ?string
    {
        if (self::resolve($reference) === null) {
            return null;
        }

        return URL::temporarySignedRoute(
            'timesheet.services.file',
            now()->addMinutes(15),
            ['kind' => 'deliverable', 'id' => $reference],
        );
    }

    /** @return array{client_id: int, path: string, disk: string, visible: bool}|null */
    public static function resolve(string $reference): ?array
    {
        $decoded = base64_decode(strtr($reference, '-_', '+/'), true);

        if ($decoded === false) {
            return null;
        }

        try {
            $data = json_decode(Crypt::decryptString($decoded), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        if (! is_array($data) || ! is_int($data['c'] ?? null) || ! is_string($data['p'] ?? null)
            || ! is_string($data['d'] ?? null) || ! is_bool($data['v'] ?? null)) {
            return null;
        }

        return ['client_id' => $data['c'], 'path' => $data['p'], 'disk' => $data['d'], 'visible' => $data['v']];
    }
}
