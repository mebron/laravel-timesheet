<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Defaults;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use Mebron\Timesheet\Contracts\Services\BatchDocumentStore;
use Mebron\Timesheet\Data\Services\ClientDocumentData;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientDocument;

final readonly class LocalDocumentStore implements BatchDocumentStore
{
    public function __construct(private Repository $config) {}

    public function types(): array
    {
        $types = $this->config->get('timesheet.services.document_types', []);

        return is_array($types) ? $types : [];
    }

    public function forClient(Client $client): array
    {
        return $this->forClients([$client])[(int) $client->getKey()] ?? [];
    }

    public function forClients(array $clients): array
    {
        $ids = array_map(fn (Client $client): int => (int) $client->getKey(), $clients);
        $documents = ClientDocument::query()->whereIn('client_id', $ids)->orderBy('id')->get();

        $list = [];

        foreach ($documents as $document) {
            $list[(int) $document->getAttribute('client_id')][] = new ClientDocumentData(
                reference: (string) $document->getKey(),
                type: (string) $document->getAttribute('type'),
                label: (string) $document->getAttribute('label'),
                expiresOn: $document->getAttribute('expires_on') instanceof CarbonImmutable
                    ? $document->getAttribute('expires_on') : null,
                url: URL::temporarySignedRoute(
                    'timesheet.services.file',
                    now()->addMinutes(15),
                    ['kind' => 'document', 'id' => (string) $document->getKey()],
                ),
            );
        }

        return $list;
    }

    public function store(Client $client, string $type, UploadedFile $file, ?CarbonImmutable $expiresOn, Authenticatable $actor): string
    {
        if (! array_key_exists($type, $this->types())) {
            throw new InvalidArgumentException("Unknown document type [{$type}].");
        }

        $disk = $this->disk();
        $path = $file->store('timesheet/clients/'.$client->getKey().'/documents', $disk);

        if ($path === false) {
            throw new InvalidArgumentException('The document could not be stored.');
        }

        $document = new ClientDocument;
        $document->forceFill([
            'client_id' => $client->getKey(),
            'type' => $type,
            'label' => $this->types()[$type],
            'path' => $path,
            'disk' => $disk,
            'expires_on' => $expiresOn?->toDateString(),
            'uploaded_by' => $actor->getAuthIdentifier(),
        ])->save();

        return (string) $document->getKey();
    }

    private function disk(): string
    {
        $disk = $this->config->get('timesheet.services.storage_disk', 'local');

        return is_string($disk) ? $disk : 'local';
    }
}
