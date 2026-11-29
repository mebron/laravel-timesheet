<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums;

use Carbon\CarbonImmutable;

enum ReportPeriod: string
{
    case Week = 'week';
    case Month = 'month';

    public function start(CarbonImmutable $date, int $weekStartsOn): CarbonImmutable
    {
        return match ($this) {
            self::Week => $date->subDays(($date->dayOfWeekIso - $weekStartsOn + 7) % 7),
            self::Month => $date->startOfMonth(),
        };
    }

    public function end(CarbonImmutable $start): CarbonImmutable
    {
        return match ($this) {
            self::Week => $start->addDays(6),
            self::Month => $start->endOfMonth(),
        };
    }
}
