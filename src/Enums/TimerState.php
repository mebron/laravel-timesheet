<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums;

enum TimerState: string
{
    case Running = 'running';
    case PendingNote = 'pending_note';
}
