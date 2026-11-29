<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Enums\TimerState;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;
use Mebron\Timesheet\Support\HostUser;

final class TimerSession extends Model
{
    use UsesUtcTimestamps;

    protected $table = 'timesheet_timer_sessions';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'started_at' => UtcDateTime::class,
            'stopped_at' => UtcDateTime::class,
            'state' => TimerState::class,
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
}
