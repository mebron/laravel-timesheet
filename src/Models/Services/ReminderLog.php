<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;
use Mebron\Timesheet\Support\HostUser;

final class ReminderLog extends Model
{
    use UsesUtcTimestamps;

    public $timestamps = false;

    protected $table = 'timesheet_reminder_log';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'sent_on' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<Model&Authenticatable, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(app(HostUser::class)->model()::class, 'recipient_id');
    }
}
