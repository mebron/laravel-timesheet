<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;

final class TemplateStage extends Model
{
    use UsesUtcTimestamps;

    protected $table = 'timesheet_service_template_stages';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'position' => 'integer',
            'offset_days' => 'integer',
            'is_filing' => 'boolean',
            'awaits_client' => AwaitsClient::class,
        ];
    }

    /** @return BelongsTo<ServiceTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(ServiceTemplate::class, 'template_id');
    }
}
