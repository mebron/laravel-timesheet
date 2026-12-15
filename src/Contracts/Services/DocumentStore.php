<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Contracts\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Mebron\Timesheet\Data\Services\ClientDocumentData;
use Mebron\Timesheet\Models\Client;

interface DocumentStore
{
    /** @return array<string, string> type key => label */
    public function types(): array;

    /** @return list<ClientDocumentData> */
    public function forClient(Client $client): array;

    /** @return string Opaque document reference. */
    public function store(Client $client, string $type, UploadedFile $file, ?CarbonImmutable $expiresOn, Authenticatable $actor): string;
}
