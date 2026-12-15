<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Support\Services;

use Carbon\CarbonImmutable;
use Mebron\Timesheet\Enums\Services\Frequency;

final class PeriodCalculator
{
    public function periodContaining(Frequency $f, CarbonImmutable $date): Period
    {
        $date = $date->startOfDay();

        return match ($f) {
            Frequency::OneOff => new Period($date, $date, 'One-off'),
            Frequency::Monthly => new Period($date->startOfMonth(), $date->endOfMonth()->startOfDay(), $date->format('M Y')),
            Frequency::Quarterly => $this->span($date->year, intdiv($date->month - 1, 3) * 3 + 1, 3, 'Q'.$date->quarter.' '.$date->year),
            Frequency::HalfYearly => $this->span($date->year, $date->month <= 6 ? 1 : 7, 6, 'H'.($date->month <= 6 ? 1 : 2).' '.$date->year),
            Frequency::Yearly => $this->span($date->year, 1, 12, (string) $date->year),
        };
    }

    public function next(Frequency $f, Period $p): ?Period
    {
        if ($f === Frequency::OneOff) {
            return null;
        }

        return $this->periodContaining($f, $p->end->addDay());
    }

    private function span(int $year, int $startMonth, int $months, string $label): Period
    {
        $start = CarbonImmutable::now()->setDate($year, $startMonth, 1)->startOfDay();
        $end = $start->addMonthsNoOverflow($months - 1)->endOfMonth()->startOfDay();

        return new Period($start, $end, $label);
    }
}
