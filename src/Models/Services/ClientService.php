<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Database\Factories\Services\ClientServiceFactory;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Support\HostUser;

#[UseFactory(ClientServiceFactory::class)]
final class ClientService extends Model
{
    /** @use HasFactory<ClientServiceFactory> */
    use HasFactory;

    use UsesUtcTimestamps;

    protected $table = 'timesheet_client_services';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'start_date' => 'immutable_date',
            'end_date' => 'immutable_date',
            'frequency' => Frequency::class,
            'field_values' => 'array',
            'due_rule' => 'array',
            'fy_end_month' => 'integer',
            'status' => ServiceStatus::class,
            'discontinued_at' => UtcDateTime::class,
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<ServiceTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(ServiceTemplate::class, 'template_id');
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return HasMany<ServiceCycle, $this> */
    public function cycles(): HasMany
    {
        return $this->hasMany(ServiceCycle::class, 'client_service_id')->orderBy('period_start');
    }

    /** @return BelongsTo<Model&Authenticatable, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(app(HostUser::class)->model()::class, 'assigned_user_id');
    }

    /** @return BelongsTo<Model&Authenticatable, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(app(HostUser::class)->model()::class, 'reviewer_user_id');
    }
}
