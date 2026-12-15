<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Support\Services\PeriodCalculator;

it('finds the calendar quarter containing a date and its next', function (): void {
    $calc = new PeriodCalculator;
    $p = $calc->periodContaining(Frequency::Quarterly, CarbonImmutable::parse('2026-05-10'));

    expect($p->start->toDateString())->toBe('2026-04-01')
        ->and($p->end->toDateString())->toBe('2026-06-30')
        ->and($p->label)->toBe('Q2 2026');

    $n = $calc->next(Frequency::Quarterly, $p);
    expect($n->label)->toBe('Q3 2026')
        ->and($n->start->toDateString())->toBe('2026-07-01')
        ->and($n->end->toDateString())->toBe('2026-09-30');
});

it('handles monthly, half-yearly, yearly and one-off', function (): void {
    $calc = new PeriodCalculator;
    $d = CarbonImmutable::parse('2026-02-15');

    $m = $calc->periodContaining(Frequency::Monthly, $d);
    expect($m->start->toDateString())->toBe('2026-02-01')
        ->and($m->end->toDateString())->toBe('2026-02-28')
        ->and($m->label)->toBe('Feb 2026')
        ->and($calc->next(Frequency::Monthly, $m)->label)->toBe('Mar 2026');

    $h = $calc->periodContaining(Frequency::HalfYearly, CarbonImmutable::parse('2026-08-01'));
    expect($h->start->toDateString())->toBe('2026-07-01')
        ->and($h->end->toDateString())->toBe('2026-12-31')
        ->and($h->label)->toBe('H2 2026')
        ->and($calc->next(Frequency::HalfYearly, $h)->label)->toBe('H1 2027');

    $y = $calc->periodContaining(Frequency::Yearly, $d);
    expect($y->start->toDateString())->toBe('2026-01-01')
        ->and($y->end->toDateString())->toBe('2026-12-31')
        ->and($y->label)->toBe('2026')
        ->and($calc->next(Frequency::Yearly, $y)->label)->toBe('2027');

    $o = $calc->periodContaining(Frequency::OneOff, $d);
    expect($o->start->toDateString())->toBe('2026-02-15')
        ->and($o->end->toDateString())->toBe('2026-02-15')
        ->and($o->label)->toBe('One-off')
        ->and($calc->next(Frequency::OneOff, $o))->toBeNull();
});
