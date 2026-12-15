<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Contracts\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Mebron\Timesheet\Models\Client;

interface DeliverablePublisher
{
    /** @return string Opaque deliverable reference. */
    public function publish(Client $client, UploadedFile $file, string $label, bool $visibleToClient, Authenticatable $actor): string;

    public function url(string $reference): ?string;
}
