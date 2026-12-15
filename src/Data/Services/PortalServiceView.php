<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Data\Services;

use Carbon\CarbonImmutable;

/**
 * Client-safe projection of a service. It never carries delay reasons or explanations,
 * internal notes, working files or audit data.
 */
final readonly class PortalServiceView
{
    /**
     * @param  list<array<string, mixed>>  $cycles  Each cycle: period_label, status, due_date, plus lists of
     *                                              stages (name, planned_date, actual_date, status),
     *                                              notes (body, filing_reference, created_at) and
     *                                              files (kind, label, url).
     */
    public function __construct(
        public int $serviceId,
        public string $name,
        public ?string $contactLabel,
        public string $status,
        public ?CarbonImmutable $nextDueDate,
        public array $cycles,
    ) {}
}
