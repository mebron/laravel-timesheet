<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Events\Services;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DraftPublished implements ShouldDispatchAfterCommit
{
    public function __construct(public int $deliverableId) {}
}
