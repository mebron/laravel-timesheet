<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums\Services;

enum StageStatus: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Delayed = 'delayed';
}
