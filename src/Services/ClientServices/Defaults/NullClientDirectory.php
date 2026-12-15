<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Defaults;

use DomainException;
use Illuminate\Contracts\Auth\Authenticatable;
use Mebron\Timesheet\Contracts\Services\ClientDirectory;
use Mebron\Timesheet\Models\Client;

final class NullClientDirectory implements ClientDirectory
{
    public function search(string $term, int $limit = 50): array
    {
        return [];
    }

    public function resolve(string|int $hostKey, Authenticatable $actor): Client
    {
        throw new DomainException('No client directory is configured.');
    }

    public function all(): iterable
    {
        return [];
    }
}
