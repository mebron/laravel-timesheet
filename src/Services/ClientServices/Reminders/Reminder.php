<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\ServiceCycle;

final readonly class Reminder
{
    /** @param list<Model> $recipients */
    public function __construct(
        public ReminderType $type,
        public Model $subject,
        public array $recipients,
        public string $title,
        public string $body,
        public ?string $url = null,
    ) {}

    /**
     * Builds a reminder with its title and body translated from `timesheet::services.reminders.{type}`.
     *
     * @param  list<Authenticatable|null>  $recipients  Missing recipients are dropped.
     * @param  array<string, string|int>  $params
     */
    public static function make(ReminderType $type, Model $subject, array $recipients, array $params, ?string $url = null): self
    {
        return new self(
            $type,
            $subject,
            array_values(array_filter($recipients, fn ($recipient): bool => $recipient instanceof Model)),
            self::translate("reminders.{$type->value}.title", $params),
            self::translate("reminders.{$type->value}.body", $params),
            $url,
        );
    }

    /** Snooze key: "{type}:{subject_type}:{subject_id}". */
    public static function key(ReminderType $type, string $subjectType, int|string $subjectId): string
    {
        return $type->value.':'.$subjectType.':'.$subjectId;
    }

    public function subjectType(): string
    {
        return class_basename($this->subject);
    }

    public function subjectId(): int
    {
        return (int) $this->subject->getKey();
    }

    /** @return array<string, string> */
    public static function serviceParams(ClientService $service): array
    {
        return [
            'service' => (string) $service->getAttribute('name'),
            'client' => (string) $service->client?->getAttribute('name'),
        ];
    }

    /** @return array<string, string> */
    public static function cycleParams(ServiceCycle $cycle): array
    {
        $service = $cycle->service;

        return ($service === null ? ['service' => '', 'client' => ''] : self::serviceParams($service)) + [
            'period' => (string) $cycle->getAttribute('period_label'),
            'due' => (string) ReminderSettings::date($cycle, 'due_date')?->toDateString(),
        ];
    }

    /** @param list<string> $labels */
    public static function list(array $labels): string
    {
        return $labels === [] ? self::translate('reminders.none') : implode(', ', $labels);
    }

    /** @param array<string, string|int> $params */
    public static function translate(string $key, array $params = []): string
    {
        $value = __('timesheet::services.'.$key, $params);

        return is_string($value) ? $value : $key;
    }
}
