<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Task;

/** @extends Factory<Task> */
final class TaskFactory extends Factory
{
    protected $model = Task::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'name' => 'Synthetic task',
            'code' => 'TEST-'.strtoupper(Str::random(12)),
        ];
    }
}
