<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class TimeEntrySubmitted implements ShouldDispatchAfterCommit
{
    public function __construct(public int $entryId) {}
}
