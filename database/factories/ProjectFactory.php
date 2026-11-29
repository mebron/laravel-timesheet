<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;

/** @extends Factory<Project> */
final class ProjectFactory extends Factory
{
    protected $model = Project::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'name' => 'Synthetic project',
            'code' => 'TEST-'.strtoupper(Str::random(12)),
        ];
    }
}
