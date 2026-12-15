<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Data\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Support\WorkCalendar;

final readonly class ServiceReportFilters
{
    private function __construct(
        public ?string $from,
        public ?string $to,
        public ?int $templateId,
        public ?int $assignedUserId,
        public ?int $clientId,
    ) {}

    public static function none(): self
    {
        return new self(null, null, null, null, null);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $data = Validator::make($data, [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'templateId' => ['nullable', 'integer', 'min:1'],
            'assignedUserId' => ['nullable', 'integer', 'min:1'],
            'clientId' => ['nullable', 'integer', 'min:1'],
        ])->validate();

        $from = isset($data['from']) ? (string) $data['from'] : null;
        $to = isset($data['to']) ? (string) $data['to'] : null;

        if ($from !== null && $to !== null) {
            $calendar = app(WorkCalendar::class);
            $maximumDays = (int) config('timesheet.export_limits.max_days');

            if ($calendar->day($from)->diffInDays($calendar->day($to)) + 1 > $maximumDays) {
                throw ValidationException::withMessages(['to' => (string) __('timesheet::reports.date_limit', ['days' => $maximumDays])]);
            }
        }

        return new self(
            $from,
            $to,
            isset($data['templateId']) ? (int) $data['templateId'] : null,
            isset($data['assignedUserId']) ? (int) $data['assignedUserId'] : null,
            isset($data['clientId']) ? (int) $data['clientId'] : null,
        );
    }
}
