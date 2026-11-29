<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Support;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Validation\ValidationException;
use LogicException;
use Mebron\Timesheet\Contracts\Clock;

final readonly class WorkCalendar
{
    public function __construct(
        private Repository $config,
        private Clock $clock,
    ) {}

    public function timezone(): DateTimeZone
    {
        $timezone = $this->config->get('timesheet.timezone');

        if (! is_string($timezone)) {
            throw new LogicException('The organization time zone must be configured.');
        }

        return new DateTimeZone($timezone);
    }

    public function today(): CarbonImmutable
    {
        return $this->clock->now()->setTimezone($this->timezone())->startOfDay();
    }

    public function day(string $date): CarbonImmutable
    {
        $day = preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->timezone())
            : false;

        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages(['work_date' => (string) __('timesheet::validation.invalid_day')]);
        }

        return CarbonImmutable::instance($day);
    }

    public function daySeconds(CarbonImmutable $day): int
    {
        return $day->addDay()->startOfDay()->getTimestamp() - $day->getTimestamp();
    }
}
