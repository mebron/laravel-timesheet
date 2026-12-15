<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Support\Services;

use Carbon\CarbonImmutable;
use Mebron\Timesheet\Contracts\Clock;

final class OrgToday
{
    /** The organisation's calendar day as a plain date, so it compares with stored dates. */
    public static function from(Clock $clock): CarbonImmutable
    {
        $local = $clock->now()->setTimezone((string) config('timesheet.timezone'));

        return CarbonImmutable::parse($local->toDateString(), 'UTC')->startOfDay();
    }
}
