<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Database\Factories\Services\ServiceCycleFactory;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;
use Mebron\Timesheet\Support\HostUser;
use Mebron\Timesheet\Support\Services\DelayEvaluator;

#[UseFactory(ServiceCycleFactory::class)]
final class ServiceCycle extends Model
{
    /** @use HasFactory<ServiceCycleFactory> */
    use HasFactory;

    use UsesUtcTimestamps;

    protected $table = 'timesheet_service_cycles';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'period_start' => 'immutable_date',
            'period_end' => 'immutable_date',
            'due_date' => 'immutable_date',
            'original_due_date' => 'immutable_date',
            'status' => CycleStatus::class,
            'closure_requested_at' => UtcDateTime::class,
            'closed_at' => UtcDateTime::class,
        ];
    }

    /** @return BelongsTo<ClientService, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(ClientService::class, 'client_service_id');
    }

    /** @return HasMany<CycleStage, $this> */
    public function stages(): HasMany
    {
        return $this->hasMany(CycleStage::class, 'cycle_id')->orderBy('position');
    }

    /** @return HasMany<CycleNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(CycleNote::class, 'cycle_id')->orderBy('id');
    }

    /** @return HasMany<CycleDeliverable, $this> */
    public function deliverables(): HasMany
    {
        return $this->hasMany(CycleDeliverable::class, 'cycle_id')->orderBy('id');
    }

    /** @return HasMany<DocumentRequest, $this> */
    public function documentRequests(): HasMany
    {
        return $this->hasMany(DocumentRequest::class, 'cycle_id')->orderBy('id');
    }

    /** @return BelongsTo<Model&Authenticatable, $this> */
    public function closureRequester(): BelongsTo
    {
        return $this->belongsTo(app(HostUser::class)->model()::class, 'closure_requested_by');
    }

    /** @return BelongsTo<Model&Authenticatable, $this> */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(app(HostUser::class)->model()::class, 'closed_by');
    }

    /** Whether any stage is delayed (by status or by the delay rule) or the due date has passed. */
    public function isFlagged(CarbonImmutable $today): bool
    {
        $due = $this->getAttribute('due_date');

        if ($due instanceof CarbonImmutable && $due->toDateString() < $today->toDateString()) {
            return true;
        }

        $evaluator = new DelayEvaluator;

        return $this->stages->contains(
            fn (CycleStage $stage): bool => $stage->getAttribute('status') === StageStatus::Delayed
                || $evaluator->isDelayed($stage->getAttribute('planned_date'), $stage->getAttribute('actual_date'), $today),
        );
    }
}
