<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Mebron\Timesheet\Models\Services\ClientService;

/** Resolves reminder timings: template `reminder_settings[key]` first, then `timesheet.services.reminders.key`. */
final readonly class ReminderSettings
{
    public function __construct(private Repository $config) {}

    /** @return list<int> Day offsets, e.g. [15, 7, 2]. */
    public function offsets(?ClientService $service, string $key): array
    {
        $valid = fn (mixed $value): bool => is_array($value) && array_is_list($value)
            && array_all($value, fn ($day): bool => is_int($day) && $day > 0);

        $override = $this->override($service, $key);
        $value = $valid($override) ? $override : $this->config->get('timesheet.services.reminders.'.$key);

        /** @var list<int> */
        return $valid($value) ? $value : [];
    }

    /** A repeat interval in days (always at least 1). */
    public function every(?ClientService $service, string $key): int
    {
        $override = $this->override($service, $key);
        $value = is_int($override) && $override > 0 ? $override : $this->config->get('timesheet.services.reminders.'.$key);

        return is_int($value) && $value > 0 ? $value : 1;
    }

    public function documentExpiryEnabled(): bool
    {
        return $this->config->get('timesheet.services.reminders.document_expiry_enabled') === true;
    }

    /** The organisation calendar day of a stored UTC instant, as a plain date at UTC midnight. */
    public function orgDate(CarbonImmutable $instant): CarbonImmutable
    {
        $local = $instant->setTimezone((string) $this->config->get('timesheet.timezone', 'UTC'));

        return CarbonImmutable::parse($local->toDateString(), 'UTC')->startOfDay();
    }

    /** Whole calendar days from $from to $to (negative when $to is earlier). */
    public static function daysBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $from = CarbonImmutable::parse($from->toDateString(), 'UTC');

        return (int) round($from->diffInDays(CarbonImmutable::parse($to->toDateString(), 'UTC'), false));
    }

    /** A cast date/datetime attribute as CarbonImmutable, or null. */
    public static function date(Model $model, string $attribute): ?CarbonImmutable
    {
        $value = $model->getAttribute($attribute);

        return $value instanceof CarbonImmutable ? $value : null;
    }

    private function override(?ClientService $service, string $key): mixed
    {
        $settings = $service?->template?->getAttribute('reminder_settings');

        return is_array($settings) ? ($settings[$key] ?? null) : null;
    }
}
