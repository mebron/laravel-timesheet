<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Mebron\Timesheet\Casts\UtcDateTime;
use Mebron\Timesheet\Models\Concerns\UsesUtcTimestamps;
use Mebron\Timesheet\Support\HostUser;

final class AuditEvent extends Model
{
    use UsesUtcTimestamps;

    public const UPDATED_AT = null;

    protected $table = 'timesheet_audit_events';

    protected static function booted(): void
    {
        self::updating(static fn () => throw new LogicException('Audit events are append only.'));
        self::deleting(static fn () => throw new LogicException('Audit events are append only.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => UtcDateTime::class,
        ];
    }

    /** @return BelongsTo<Model&Authenticatable, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(app(HostUser::class)->model()::class, 'actor_id');
    }
}
