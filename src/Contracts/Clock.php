<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Contracts;

use Carbon\CarbonImmutable;

interface Clock
{
    public function now(): CarbonImmutable;
}
