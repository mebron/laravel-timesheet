<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums\Services;

enum DueAnchor: string
{
    case PeriodEnd = 'period_end';
    case FyEnd = 'fy_end';
    case StartDate = 'start_date';
}
