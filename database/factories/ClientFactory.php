<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Mebron\Timesheet\Enums\ClientType;
use Mebron\Timesheet\Models\Client;

/** @extends Factory<Client> */
final class ClientFactory extends Factory
{
    protected $model = Client::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'Synthetic client',
            'code' => 'TEST-'.strtoupper(Str::random(12)),
            'type' => ClientType::External,
        ];
    }
}
