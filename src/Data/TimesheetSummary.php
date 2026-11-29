<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Data;

final readonly class TimesheetSummary
{
    /** @param array<string, array<int, int>> $secondsByDateAndTask */
    public function __construct(
        public string $startDate,
        public string $endDate,
        public int $totalSeconds,
        public array $secondsByDateAndTask,
    ) {}
}
