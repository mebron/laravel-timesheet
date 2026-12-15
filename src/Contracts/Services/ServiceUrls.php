<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Contracts\Services;

/** Resolves links into the optional admin panel; returns null when no panel serves the module. */
interface ServiceUrls
{
    /** Link to the staff workspace of a cycle. */
    public function cycleWorkspace(int $cycleId): ?string;
}
