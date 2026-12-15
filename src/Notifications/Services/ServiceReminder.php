<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Notifications\Services;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Mebron\Timesheet\Services\ClientServices\Reminders\Reminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;

/** Sent synchronously so the package never requires a queue worker. */
final class ServiceReminder extends Notification
{
    public const string MODULE = 'timesheet_services';

    public function __construct(
        public readonly ReminderType $type,
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $url,
        public readonly string $subjectType,
        public readonly int $subjectId,
    ) {}

    public static function from(Reminder $reminder): self
    {
        return new self($reminder->type, $reminder->title, $reminder->body, $reminder->url, $reminder->subjectType(), $reminder->subjectId());
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $route = method_exists($notifiable, 'routeNotificationFor') ? $notifiable->routeNotificationFor('mail', $this) : null;
        $hasEmail = (is_string($route) && trim($route) !== '') || (is_array($route) && $route !== []);

        return $hasEmail ? ['database', 'mail'] : ['database'];
    }

    /** @return array{module: string, type: string, title: string, body: string, url: ?string, subject_type: string, subject_id: int} */
    public function toArray(object $notifiable): array
    {
        return [
            'module' => self::MODULE,
            'type' => $this->type->value,
            'title' => $this->title,
            'body' => $this->body,
            'url' => $this->url,
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)->subject($this->title)->line($this->body);

        return $this->url === null ? $message : $message->action(Reminder::translate('reminders.action'), $this->url);
    }
}
