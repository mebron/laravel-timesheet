<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Defaults;

use Mebron\Timesheet\Contracts\Services\ServiceUrls;

final class NullServiceUrls implements ServiceUrls
{
    public function cycleWorkspace(int $cycleId): ?string
    {
        return null;
    }
}
