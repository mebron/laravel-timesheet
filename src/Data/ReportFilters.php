<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Data;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Support\WorkCalendar;

final readonly class ReportFilters
{
    private function __construct(
        public string $from,
        public string $to,
        public ?int $clientId,
        public ?int $employeeId,
        public ?int $projectId,
        public ?int $taskId,
        public ?EntryStatus $status,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromInput(array $data): self
    {
        $data = Validator::make($data, [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'client_id' => ['nullable', 'integer', 'min:1'],
            'employee_id' => ['nullable', 'integer'],
            'project_id' => ['nullable', 'integer', 'min:1'],
            'task_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::enum(EntryStatus::class)],
        ])->validate();

        $calendar = app(WorkCalendar::class);
        $from = $calendar->day((string) $data['from']);
        $to = $calendar->day((string) $data['to']);
        $maximumDays = (int) config('timesheet.export_limits.max_days');

        if ($from->diffInDays($to) + 1 > $maximumDays) {
            throw ValidationException::withMessages(['to' => (string) __('timesheet::reports.date_limit', ['days' => $maximumDays])]);
        }

        $status = $data['status'] ?? null;

        return new self(
            $from->toDateString(),
            $to->toDateString(),
            isset($data['client_id']) ? (int) $data['client_id'] : null,
            isset($data['employee_id']) ? (int) $data['employee_id'] : null,
            isset($data['project_id']) ? (int) $data['project_id'] : null,
            isset($data['task_id']) ? (int) $data['task_id'] : null,
            $status instanceof EntryStatus ? $status : (is_string($status) ? EntryStatus::from($status) : null),
        );
    }
}
