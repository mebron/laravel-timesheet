<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Database\Factories\Services;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\ServiceCycle;

/** @extends Factory<CycleStage> */
final class CycleStageFactory extends Factory
{
    protected $model = CycleStage::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'cycle_id' => ServiceCycle::factory(),
            'name' => 'Synthetic stage',
            'position' => 1,
            'is_filing' => false,
            'status' => StageStatus::Pending,
        ];
    }
}
