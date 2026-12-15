<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Database\Factories\Services;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\ServiceCycle;

/** @extends Factory<ServiceCycle> */
final class ServiceCycleFactory extends Factory
{
    protected $model = ServiceCycle::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'client_service_id' => ClientService::factory(),
            'period_start' => '2026-07-01',
            'period_end' => '2026-09-30',
            'period_label' => 'Q3 2026',
            'due_date' => '2026-10-28',
            'original_due_date' => '2026-10-28',
            'status' => CycleStatus::Open,
        ];
    }
}
