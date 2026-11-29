<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Data;

final readonly class ReportSummary
{
    /**
     * @param  list<ReportGroup>  $groups
     * @param  array<string, int>  $bucketSeconds
     */
    public function __construct(
        public array $groups,
        public array $bucketSeconds,
        public int $totalSeconds,
        public int $distinctStaff,
        public int $internalSeconds,
    ) {}

    public function externalSeconds(): int
    {
        return $this->totalSeconds - $this->internalSeconds;
    }
}
