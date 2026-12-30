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
        $this->event($actor, $subject, $event, $reason, $metadata)->save();
    }

    /**
     * One insert for the same event on many subjects.
     *
     * @param  iterable<Model>  $subjects
     */
    public function recordMany(Authenticatable $actor, iterable $subjects, string $event, ?string $reason = null): void
    {
        $rows = [];

        foreach ($subjects as $subject) {
            $rows[] = $this->event($actor, $subject, $event, $reason, [])->getAttributes();
        }

        AuditEvent::query()->insert($rows);
    }

    /** @param array<string, scalar|null> $metadata */
    private function event(Authenticatable $actor, Model $subject, string $event, ?string $reason, array $metadata): AuditEvent
    {
        return (new AuditEvent)->forceFill([
            'actor_id' => $actor->getAuthIdentifier(),
            'subject_type' => class_basename($subject),
            'subject_id' => $subject->getKey(),
            'event' => $event,
            'reason' => $reason,
            'metadata' => $metadata,
            'created_at' => now('UTC'),
        ]);
    }
}
