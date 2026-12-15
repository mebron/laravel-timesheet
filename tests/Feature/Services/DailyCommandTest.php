<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

function withDailyFixture(string $now, Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse($now, 'UTC')));
        $test($fixture);
    } finally {
        $fixture->down();
    }
}

/** @param array<string, mixed> $attributes */
function monthlyService(RecordsFixture $fixture, array $attributes = []): ClientService
{
    $service = ClientService::factory()->create($attributes + [
        'assigned_user_id' => $fixture->employee()->getKey(),
        'reviewer_user_id' => $fixture->employee()->getKey(),
        'frequency' => Frequency::Monthly,
        'status' => ServiceStatus::Active,
        'due_rule' => ['anchor' => 'period_end', 'offset' => 10, 'unit' => 'days'],
        'created_at' => '2026-01-01 08:00:00',
    ]);
    $cycle = ServiceCycle::factory()->create([
        'client_service_id' => $service->getKey(),
        'period_start' => '2026-01-01', 'period_end' => '2026-01-31', 'period_label' => 'Jan 2026',
        'due_date' => '2026-02-10', 'original_due_date' => '2026-02-10',
    ]);
    CycleStage::factory()->create([
        'cycle_id' => $cycle->getKey(), 'name' => 'Filed', 'position' => 0, 'is_filing' => true,
        'planned_date' => '2026-02-08', 'original_planned_date' => '2026-02-08',
    ]);

    return $service;
}

it('creates the next cycle with a due date from the rule', function (): void {
    withDailyFixture('2026-02-01 09:00:00', function (RecordsFixture $fx): void {
        $service = monthlyService($fx);

        $this->artisan('timesheet:services:daily')
            ->expectsOutput('Created 1 cycle(s); marked 0 stage(s) delayed.')
            ->assertExitCode(0);

        $feb = ServiceCycle::query()->where('client_service_id', $service->getKey())->whereDate('period_start', '2026-02-01')->firstOrFail();
        expect($feb->getAttribute('due_date')->toDateString())->toBe('2026-03-10')
            ->and($feb->stages()->count())->toBe(1);
    });
});

it('is safe to run twice', function (): void {
    withDailyFixture('2026-02-01 09:00:00', function (RecordsFixture $fx): void {
        $service = monthlyService($fx);

        $this->artisan('timesheet:services:daily')->assertExitCode(0);
        $this->artisan('timesheet:services:daily')->expectsOutput('Created 0 cycle(s); marked 0 stage(s) delayed.')->assertExitCode(0);

        expect(ServiceCycle::query()->where('client_service_id', $service->getKey())->count())->toBe(2);
    });
});

it('catches up on missed periods', function (): void {
    withDailyFixture('2026-04-02 09:00:00', function (RecordsFixture $fx): void {
        $service = monthlyService($fx);

        $this->artisan('timesheet:services:daily')->assertExitCode(0);

        expect(ServiceCycle::query()->where('client_service_id', $service->getKey())->count())->toBe(4);
    });
});

it('does not create a cycle before the next period starts', function (): void {
    withDailyFixture('2026-01-31 09:00:00', function (RecordsFixture $fx): void {
        $service = monthlyService($fx);

        $this->artisan('timesheet:services:daily')->assertExitCode(0);

        expect(ServiceCycle::query()->where('client_service_id', $service->getKey())->count())->toBe(1);
    });
});

it('does not create cycles past the service end date', function (): void {
    withDailyFixture('2026-03-05 09:00:00', function (RecordsFixture $fx): void {
        $service = monthlyService($fx, ['end_date' => '2026-01-31']);

        $this->artisan('timesheet:services:daily')->assertExitCode(0);

        expect(ServiceCycle::query()->where('client_service_id', $service->getKey())->count())->toBe(1);
    });
});

it('skips one-off and inactive services', function (): void {
    withDailyFixture('2026-03-05 09:00:00', function (RecordsFixture $fx): void {
        $oneOff = monthlyService($fx, ['frequency' => Frequency::OneOff]);
        $paused = monthlyService($fx, ['status' => ServiceStatus::Discontinued]);

        $this->artisan('timesheet:services:daily')->assertExitCode(0);

        expect(ServiceCycle::query()->whereIn('client_service_id', [$oneOff->getKey(), $paused->getKey()])->count())->toBe(2);
    });
});

it('marks overdue stages delayed', function (): void {
    withDailyFixture('2026-02-09 09:00:00', function (RecordsFixture $fx): void {
        $service = monthlyService($fx);

        $this->artisan('timesheet:services:daily')
            ->expectsOutput('Created 1 cycle(s); marked 1 stage(s) delayed.')
            ->assertExitCode(0);

        $stage = CycleStage::query()->whereIn('cycle_id', $service->cycles()->select('id'))->whereDate('planned_date', '2026-02-08')->firstOrFail();
        expect($stage->getAttribute('status'))->toBe(StageStatus::Delayed);
    });
});

it('isolates a failing service, still marks overdue stages and exits non-zero', function (): void {
    withDailyFixture('2026-02-09 09:00:00', function (RecordsFixture $fx): void {
        $broken = monthlyService($fx, ['due_rule' => ['anchor' => 'not_an_anchor', 'offset' => 1, 'unit' => 'days']]);
        $healthy = monthlyService($fx);

        $this->artisan('timesheet:services:daily')
            ->expectsOutputToContain("Service #{$broken->getKey()} failed:")
            ->expectsOutput('Created 1 cycle(s); marked 2 stage(s) delayed.')
            ->assertExitCode(1);

        expect(ServiceCycle::query()->where('client_service_id', $broken->getKey())->count())->toBe(1)
            ->and(ServiceCycle::query()->where('client_service_id', $healthy->getKey())->count())->toBe(2);
    });
});
