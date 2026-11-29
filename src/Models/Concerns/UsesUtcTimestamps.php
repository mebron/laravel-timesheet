<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models\Concerns;

use Illuminate\Support\Carbon;

trait UsesUtcTimestamps
{
    public function freshTimestamp(): Carbon
    {
        return Carbon::now('UTC');
    }
}
