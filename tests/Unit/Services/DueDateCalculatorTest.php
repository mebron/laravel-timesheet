<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Support\Services\DueDateCalculator;
use Mebron\Timesheet\Support\Services\PeriodCalculator;

function periodFor(Frequency $f, string $date)
{
    return (new PeriodCalculator)->periodContaining($f, CarbonImmutable::parse($date));
}

it('computes VAT due date from period end plus days', function (): void {
    $due = (new DueDateCalculator)->dueDate(
        ['anchor' => 'period_end', 'offset' => 28, 'unit' => 'days'],
        periodFor(Frequency::Quarterly, '2026-05-10'),
        CarbonImmutable::parse('2026-01-01'),
        null,
    );
    expect($due->toDateString())->toBe('2026-07-28');
});

it('computes corporate tax due date from fy end plus months', function (): void {
    $due = (new DueDateCalculator)->dueDate(
        ['anchor' => 'fy_end', 'offset' => 9, 'unit' => 'months'],
        periodFor(Frequency::Yearly, '2026-03-01'),
        CarbonImmutable::parse('2026-01-01'),
        12,
    );
    expect($due->toDateString())->toBe('2027-09-30');
});

it('does not overflow when adding months', function (): void {
    $due = (new DueDateCalculator)->dueDate(
        ['anchor' => 'period_end', 'offset' => 1, 'unit' => 'months'],
        periodFor(Frequency::Monthly, '2026-01-10'),
        CarbonImmutable::parse('2026-01-01'),
        null,
    );
    expect($due->toDateString())->toBe('2026-02-28');
});

it('supports start_date anchor and returns null for empty or incomplete rules', function (): void {
    $calc = new DueDateCalculator;
    $p = periodFor(Frequency::Monthly, '2026-01-10');
    $start = CarbonImmutable::parse('2026-03-05');

    expect($calc->dueDate(['anchor' => 'start_date', 'offset' => 10, 'unit' => 'days'], $p, $start, null)->toDateString())->toBe('2026-03-15')
        ->and($calc->dueDate([], $p, $start, null))->toBeNull()
        ->and($calc->dueDate(['anchor' => 'fy_end', 'offset' => 1, 'unit' => 'days'], $p, $start, null))->toBeNull();
});

it('computes stage planned dates from an offset', function (): void {
    $calc = new DueDateCalculator;
    $due = CarbonImmutable::parse('2026-07-28');

    expect($calc->stagePlannedDate($due, -7)->toDateString())->toBe('2026-07-21')
        ->and($calc->stagePlannedDate($due, null))->toBeNull();
});
