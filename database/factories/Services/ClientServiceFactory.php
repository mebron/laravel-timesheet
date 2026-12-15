<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Database\Factories\Services;

use Illuminate\Database\Eloquent\Factories\Factory;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Services\ClientService;

/** @extends Factory<ClientService> */
final class ClientServiceFactory extends Factory
{
    protected $model = ClientService::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'project_id' => fn (array $attributes): int|string => Project::factory()
                ->create(['client_id' => $attributes['client_id']])
                ->getKey(),
            'name' => 'Synthetic client service',
            'start_date' => '2026-01-01',
            'frequency' => Frequency::Quarterly,
            'status' => ServiceStatus::Active,
        ];
    }
}
