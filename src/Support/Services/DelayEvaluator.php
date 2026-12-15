<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Support\Services;

use Carbon\CarbonImmutable;

/** The single delay rule: finished after plan, or still unfinished once the plan has passed. */
final readonly class DelayEvaluator
{
    public function isDelayed(?CarbonImmutable $planned, ?CarbonImmutable $actual, CarbonImmutable $today): bool
    {
        if ($planned === null) {
            return false;
        }

        if ($actual !== null) {
            return $actual->startOfDay()->greaterThan($planned->startOfDay());
        }

        return $planned->startOfDay()->lessThan($today->startOfDay());
    }
}
