<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Models\Services\ReminderSnooze;
use Mebron\Timesheet\Notifications\Services\ServiceReminder;

final readonly class SnoozeService
{
    public function __construct(private Clock $clock, private Repository $config) {}

    public function snooze(Authenticatable $actor, string $notificationId, CarbonImmutable $until): void
    {
        $notification = $actor instanceof Model ? DatabaseNotification::query()
            ->whereKey($notificationId)
            ->where('notifiable_type', $actor->getMorphClass())
            ->where('notifiable_id', $actor->getKey())
            ->first() : null;

        $data = $notification?->getAttribute('data');
        $type = is_array($data) && ($data['module'] ?? null) === ServiceReminder::MODULE && is_string($data['type'] ?? null)
            ? ReminderType::tryFrom($data['type']) : null;

        if ($type === null || ! $type->isSnoozable() || ! is_string($data['subject_type'] ?? null) || ! is_int($data['subject_id'] ?? null)) {
            throw ValidationException::withMessages(['notification' => 'This reminder cannot be snoozed.']);
        }

        $now = $this->clock->now();
        $maxDays = $this->config->get('timesheet.services.snooze_max_days', 2);
        $latest = $now->addDays(is_int($maxDays) ? $maxDays : 2);

        if ($until->lessThanOrEqualTo($now) || $until->greaterThan($latest)) {
            throw ValidationException::withMessages(['until' => 'A reminder may be snoozed for up to '.(is_int($maxDays) ? $maxDays : 2).' days.']);
        }

        $key = Reminder::key($type, $data['subject_type'], $data['subject_id']);
        $snooze = ReminderSnooze::query()->where('user_id', $actor->getAuthIdentifier())->where('notifiable_key', $key)->first()
            ?? new ReminderSnooze;

        $snooze->forceFill(['user_id' => $actor->getAuthIdentifier(), 'notifiable_key' => $key, 'snoozed_until' => $until->utc()])->save();
    }
}
