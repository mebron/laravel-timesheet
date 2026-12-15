<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Mebron\Timesheet\Support\Services\DelayEvaluator;

$d = fn (string $date): CarbonImmutable => CarbonImmutable::parse($date, 'UTC');

it('is delayed when the actual date is after the planned date', function () use ($d): void {
    expect((new DelayEvaluator)->isDelayed($d('2026-07-10'), $d('2026-07-11'), $d('2026-07-20')))->toBeTrue()
        ->and((new DelayEvaluator)->isDelayed($d('2026-07-10'), $d('2026-07-10'), $d('2026-07-20')))->toBeFalse()
        ->and((new DelayEvaluator)->isDelayed($d('2026-07-10'), $d('2026-07-09'), $d('2026-07-20')))->toBeFalse();
});

it('is delayed when the planned date has passed with no actual date', function () use ($d): void {
    expect((new DelayEvaluator)->isDelayed($d('2026-07-10'), null, $d('2026-07-11')))->toBeTrue()
        ->and((new DelayEvaluator)->isDelayed($d('2026-07-10'), null, $d('2026-07-10')))->toBeFalse();
});

it('is never delayed without a planned date', function () use ($d): void {
    expect((new DelayEvaluator)->isDelayed(null, null, $d('2026-07-11')))->toBeFalse()
        ->and((new DelayEvaluator)->isDelayed(null, $d('2026-07-11'), $d('2026-07-11')))->toBeFalse();
});
