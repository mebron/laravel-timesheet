<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Mebron\Timesheet\Models\AuditEvent;

final class AuditLog
{
    /** @param array<string, scalar|null> $metadata */
    public function record(Authenticatable $actor, Model $subject, string $event, ?string $reason = null, array $metadata = []): void
    {
        (new AuditEvent)->forceFill([
            'actor_id' => $actor->getAuthIdentifier(),
            'subject_type' => class_basename($subject),
            'subject_id' => $subject->getKey(),
            'event' => $event,
            'reason' => $reason,
            'metadata' => $metadata,
            'created_at' => now('UTC'),
        ])->save();
    }
}
