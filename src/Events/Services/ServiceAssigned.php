<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Events\Services;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class ServiceAssigned implements ShouldDispatchAfterCommit
{
    public function __construct(public int $serviceId, public int|string $assigneeId) {}
}
