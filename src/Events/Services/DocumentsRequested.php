<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Events\Services;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DocumentsRequested implements ShouldDispatchAfterCommit
{
    /** @param list<int> $requestIds */
    public function __construct(public int $cycleId, public array $requestIds) {}
}
