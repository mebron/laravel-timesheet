<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums\Services;

enum Frequency: string
{
    case OneOff = 'one_off';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case HalfYearly = 'half_yearly';
    case Yearly = 'yearly';
}
