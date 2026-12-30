<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Models\Services\ReminderLog;
use Mebron\Timesheet\Models\Services\ReminderSnooze;
use Mebron\Timesheet\Notifications\Services\ServiceReminder;
use Ramsey\Uuid\Uuid;
use Throwable;

final readonly class ReminderDispatcher
{
    public function __construct(private Dispatcher $notifications, private Clock $clock) {}

    /**
     * Sends the reminder to each recipient at most once per day: the log row is claimed first
     * (insert-or-ignore) and only a newly claimed row is sent, so reruns are idempotent.
     *
     * @return int Notifications sent.
     */
    public function send(Reminder $reminder, CarbonImmutable $today): int
    {
        $sent = 0;
        $seen = [];
        $key = Reminder::key($reminder->type, $reminder->subjectType(), $reminder->subjectId());

        foreach ($reminder->recipients as $recipient) {
            $recipientId = $recipient->getKey();

            if ($recipientId === null || isset($seen[(string) $recipientId]) || ! method_exists($recipient, 'routeNotificationFor')) {
                continue;
            }

            $seen[(string) $recipientId] = true;

            if ($reminder->type->isSnoozable() && $this->snoozed($recipientId, $key)) {
                continue;
            }

            $log = [
                'reminder_type' => $reminder->type->value,
                'subject_type' => $reminder->subjectType(),
                'subject_id' => $reminder->subjectId(),
                'recipient_id' => $recipientId,
                'sent_on' => $today->toDateString(),
            ];

            if (ReminderLog::query()->insertOrIgnore($log) === 0) {
                continue;
            }

            try {
                $this->deliver($recipient, $reminder, implode('|', $log));
                $sent++;
            } catch (Throwable $e) {
                // Release the claim so a later run can retry; one failing recipient must not stop the rest.
                ReminderLog::query()->where($log)->delete();
                report($e);
            }
        }

        return $sent;
    }

    /**
     * The notification id is derived from the log claim, so a retry after a failed email recognises the
     * in-app notification that was already stored and only sends the email again.
     */
    private function deliver(Model $recipient, Reminder $reminder, string $claim): void
    {
        $notification = ServiceReminder::from($reminder);
        $notification->id = Uuid::uuid5(Uuid::NAMESPACE_OID, $recipient::class.'|'.$claim)->toString();
        $stored = method_exists($recipient, 'routeNotificationFor') ? $recipient->routeNotificationFor('database', $notification) : null;

        if (! $stored instanceof MorphMany || ! $stored->whereKey($notification->id)->exists()) {
            $this->notifications->send($recipient, $notification);

            return;
        }

        $remaining = array_values(array_diff($notification->via($recipient), ['database']));

        if ($remaining !== []) {
            $this->notifications->sendNow($recipient, $notification, $remaining);
        }
    }

    private function snoozed(mixed $recipientId, string $key): bool
    {
        return ReminderSnooze::query()
            ->where('user_id', $recipientId)
            ->where('notifiable_key', $key)
            ->where('snoozed_until', '>', $this->clock->now()->utc()->toDateTimeString())
            ->exists();
    }
}
