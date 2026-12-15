<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Database\Factories\Services;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Models\Services\ServiceTemplate;

/** @extends Factory<ServiceTemplate> */
final class ServiceTemplateFactory extends Factory
{
    protected $model = ServiceTemplate::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'Synthetic service',
            'code' => 'SVC-'.strtoupper(Str::random(12)),
            'frequency' => Frequency::Quarterly,
            'is_custom' => false,
        ];
    }
}
