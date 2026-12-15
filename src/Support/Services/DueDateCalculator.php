<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Support\Services;

use Carbon\CarbonImmutable;
use Mebron\Timesheet\Enums\Services\DueAnchor;
use Mebron\Timesheet\Enums\Services\DueUnit;

final class DueDateCalculator
{
    /**
     * @param  array<string, mixed>  $rule  ['anchor' => ..., 'offset' => int, 'unit' => 'days'|'months']
     */
    public function dueDate(array $rule, Period $period, CarbonImmutable $serviceStart, ?int $fyEndMonth): ?CarbonImmutable
    {
        if ($rule === [] || ! isset($rule['anchor'])) {
            return null;
        }

        $anchor = $rule['anchor'] instanceof DueAnchor ? $rule['anchor'] : DueAnchor::from($rule['anchor']);
        $unitRaw = $rule['unit'] ?? DueUnit::Days;
        $unit = $unitRaw instanceof DueUnit ? $unitRaw : DueUnit::from($unitRaw);
        $offset = (int) ($rule['offset'] ?? 0);

        $base = match ($anchor) {
            DueAnchor::PeriodEnd => $period->end,
            DueAnchor::StartDate => $serviceStart,
            DueAnchor::FyEnd => $fyEndMonth === null
                ? null
                : $period->end->setDate($period->end->year, $fyEndMonth, 1)->endOfMonth(),
        };

        if ($base === null) {
            return null;
        }

        $base = $base->startOfDay();

        return $unit === DueUnit::Months ? $base->addMonthsNoOverflow($offset) : $base->addDays($offset);
    }

    public function stagePlannedDate(CarbonImmutable $due, ?int $offsetDays): ?CarbonImmutable
    {
        return $offsetDays === null ? null : $due->addDays($offsetDays);
    }
}
