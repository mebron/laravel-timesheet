<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums\Services;

enum CycleStatus: string
{
    case Open = 'open';
    case ClosureRequested = 'closure_requested';
    case Closed = 'closed';
}
