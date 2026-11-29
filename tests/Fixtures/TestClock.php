<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Tests\Fixtures;

use Carbon\CarbonImmutable;
use Mebron\Timesheet\Contracts\Clock;

final class TestClock implements Clock
{
    public function __construct(public CarbonImmutable $instant) {}

    public function now(): CarbonImmutable
    {
        return $this->instant;
    }
}
