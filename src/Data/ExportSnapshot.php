<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Data;

use Illuminate\Database\Eloquent\Collection;
use Mebron\Timesheet\Enums\ClientType;
use Mebron\Timesheet\Models\TimeEntry;

final readonly class ExportSnapshot
{
    public int $totalSeconds;

    public int $internalSeconds;

    public int $distinctStaff;

    /** @param Collection<int, TimeEntry> $entries */
    public function __construct(public ReportFilters $filters, public Collection $entries)
    {
        $total = 0;
        $internal = 0;
        $people = [];

        foreach ($entries as $entry) {
            $seconds = (int) $entry->getAttribute('duration_seconds');
            $type = $entry->task?->project?->client?->getAttribute('type');
            $total += $seconds;
            $people[(int) $entry->getAttribute('user_id')] = true;

            if ($type === ClientType::Internal) {
                $internal += $seconds;
            }
        }

        $this->totalSeconds = $total;
        $this->internalSeconds = $internal;
        $this->distinctStaff = count($people);
    }

    public function externalSeconds(): int
    {
        return $this->totalSeconds - $this->internalSeconds;
    }
}
