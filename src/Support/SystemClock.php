<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Support;

use Carbon\CarbonImmutable;
use Mebron\Timesheet\Contracts\Clock;

final class SystemClock implements Clock
{
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }
}
