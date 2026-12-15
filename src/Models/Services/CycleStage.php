<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models\Services;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Database\Factories\Services\CycleStageFactory;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\DelayReason;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;

#[UseFactory(CycleStageFactory::class)]
final class CycleStage extends Model
{
    /** @use HasFactory<CycleStageFactory> */
    use HasFactory;

    use UsesUtcTimestamps;

    protected $table = 'timesheet_cycle_stages';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'position' => 'integer',
            'is_filing' => 'boolean',
            'awaits_client' => AwaitsClient::class,
            'planned_date' => 'immutable_date',
            'original_planned_date' => 'immutable_date',
            'actual_date' => 'immutable_date',
            'status' => StageStatus::class,
            'delay_reason' => DelayReason::class,
            'last_reminded_at' => UtcDateTime::class,
        ];
    }

    /**
     * Stages still waiting on the client: started (in progress, or delayed once the plan passed) and not finished.
     * Shared by the client-info reminder and the dashboard so the two cannot drift apart.
     *
     * @template TBuilder of Builder<self>
     *
     * @param  TBuilder  $stages
     * @return TBuilder
     */
    public static function whereWaitingOnClient(Builder $stages): Builder
    {
        return $stages->whereNotNull('awaits_client')
            ->whereIn('status', [StageStatus::InProgress->value, StageStatus::Delayed->value])
            ->whereNull('actual_date');
    }

    /** @return BelongsTo<ServiceCycle, $this> */
    public function cycle(): BelongsTo
    {
        return $this->belongsTo(ServiceCycle::class, 'cycle_id');
    }

    /** @return HasMany<StageDateChange, $this> */
    public function dateChanges(): HasMany
    {
        return $this->hasMany(StageDateChange::class, 'stage_id')->orderBy('id');
    }
}
