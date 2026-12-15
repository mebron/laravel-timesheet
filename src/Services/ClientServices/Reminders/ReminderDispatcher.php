<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Notifications\Dispatcher;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Models\Services\ReminderLog;
use Mebron\Timesheet\Models\Services\ReminderSnooze;
use Mebron\Timesheet\Notifications\Services\ServiceReminder;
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
                $this->notifications->send($recipient, ServiceReminder::from($reminder));
                $sent++;
            } catch (Throwable $e) {
                // Release the claim so a later run can retry; one failing recipient must not stop the rest.
                ReminderLog::query()->where($log)->delete();
                report($e);
            }
        }

        return $sent;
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
