<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;
use Mebron\Timesheet\Support\HostUser;

final class CycleNote extends Model
{
    use UsesUtcTimestamps;

    public const UPDATED_AT = null;

    protected $table = 'timesheet_cycle_notes';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'share_with_client' => 'boolean',
        ];
    }

    /** @return BelongsTo<ServiceCycle, $this> */
    public function cycle(): BelongsTo
    {
        return $this->belongsTo(ServiceCycle::class, 'cycle_id');
    }

    /** @return BelongsTo<Model&Authenticatable, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(app(HostUser::class)->model()::class, 'author_id');
    }
}
