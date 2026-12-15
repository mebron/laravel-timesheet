<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;
use Mebron\Timesheet\Support\HostUser;

final class ReminderSnooze extends Model
{
    use UsesUtcTimestamps;

    protected $table = 'timesheet_reminder_snoozes';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'snoozed_until' => UtcDateTime::class,
        ];
    }

    /** @return BelongsTo<Model&Authenticatable, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(app(HostUser::class)->model()::class, 'user_id');
    }
}
