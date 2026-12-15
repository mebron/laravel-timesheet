<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders;

use Carbon\CarbonImmutable;

interface ReminderTrigger
{
    /** @return iterable<Reminder> */
    public function collect(CarbonImmutable $today): iterable;
}
