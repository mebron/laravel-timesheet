<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;
use Mebron\Timesheet\Support\HostUser;

final class TimeEntry extends Model
{
    use UsesUtcTimestamps;

    protected $table = 'timesheet_entries';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'started_at' => UtcDateTime::class,
            'stopped_at' => UtcDateTime::class,
            'submitted_at' => UtcDateTime::class,
            'approved_at' => UtcDateTime::class,
            'entry_type' => EntryType::class,
            'status' => EntryStatus::class,
            'duration_seconds' => 'integer',
            'segment_no' => 'integer',
        ];
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<Model&Authenticatable, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(app(HostUser::class)->model()::class, 'user_id');
    }

    /** @return BelongsTo<Model&Authenticatable, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(app(HostUser::class)->model()::class, 'approved_by');
    }
}
