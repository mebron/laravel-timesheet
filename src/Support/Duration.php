<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Support;

final class Duration
{
    public static function format(int $seconds): string
    {
        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
