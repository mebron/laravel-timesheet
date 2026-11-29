<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Data;

final readonly class ReportGroup
{
    /** @param array<string, int> $bucketSeconds */
    public function __construct(
        public int $id,
        public string $label,
        public int $totalSeconds,
        public int $distinctStaff,
        public array $bucketSeconds,
    ) {}
}
