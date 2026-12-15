<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models\Services;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Database\Factories\Services\ServiceTemplateFactory;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;

#[UseFactory(ServiceTemplateFactory::class)]
final class ServiceTemplate extends Model
{
    /** @use HasFactory<ServiceTemplateFactory> */
    use HasFactory;

    use UsesUtcTimestamps;

    protected $table = 'timesheet_service_templates';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'frequency' => Frequency::class,
            'is_custom' => 'boolean',
            'due_rule' => 'array',
            'reminder_settings' => 'array',
            'archived_at' => UtcDateTime::class,
        ];
    }

    /** @return HasMany<TemplateField, $this> */
    public function fields(): HasMany
    {
        return $this->hasMany(TemplateField::class, 'template_id')->orderBy('position');
    }

    /** @return HasMany<TemplateStage, $this> */
    public function stages(): HasMany
    {
        return $this->hasMany(TemplateStage::class, 'template_id')->orderBy('position');
    }

    /** @return HasMany<TemplateDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(TemplateDocument::class, 'template_id')->orderBy('id');
    }

    /** @return HasMany<ClientService, $this> */
    public function services(): HasMany
    {
        return $this->hasMany(ClientService::class, 'template_id');
    }
}
