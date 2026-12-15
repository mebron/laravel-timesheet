<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums\Services;

enum DueUnit: string
{
    case Days = 'days';
    case Months = 'months';
}
