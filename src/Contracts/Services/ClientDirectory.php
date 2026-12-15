<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Contracts\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Mebron\Timesheet\Models\Client;

interface ClientDirectory
{
    /** @return array<string, string> host key => label */
    public function search(string $term, int $limit = 50): array;

    public function resolve(string|int $hostKey, Authenticatable $actor): Client;

    /** @return iterable<string|int> */
    public function all(): iterable;
}
