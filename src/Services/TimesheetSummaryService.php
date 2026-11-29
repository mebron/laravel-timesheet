<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\DB;
use LogicException;
use Mebron\Timesheet\Data\TimesheetSummary;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Support\WorkCalendar;

final readonly class TimesheetSummaryService
{
    public function __construct(
        private Repository $config,
        private WorkCalendar $calendar,
        private TimesheetAccess $access,
    ) {}

    public function daily(Authenticatable $actor, ?string $date = null): TimesheetSummary
    {
        $this->authorize($actor);
        $day = $date === null ? $this->calendar->today() : $this->calendar->day($date);

        return $this->summary($actor, $day, $day);
    }

    public function weekly(Authenticatable $actor, ?string $date = null): TimesheetSummary
    {
        $this->authorize($actor);
        $day = $date === null ? $this->calendar->today() : $this->calendar->day($date);
        $weekStarts = $this->config->get('timesheet.week_starts_on');

        if (! is_int($weekStarts)) {
            throw new LogicException('The first day of the work week must be configured.');
        }

        $start = $day->subDays(($day->dayOfWeekIso - $weekStarts + 7) % 7);

        return $this->summary($actor, $start, $start->addDays(6));
    }

    private function summary(Authenticatable $actor, CarbonImmutable $start, CarbonImmutable $end): TimesheetSummary
    {
        $rows = DB::table('timesheet_entries')
            ->where('user_id', $actor->getAuthIdentifier())
            ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
            ->select('work_date', 'task_id')
            ->selectRaw('SUM(duration_seconds) as seconds')
            ->groupBy('work_date', 'task_id')
            ->orderBy('work_date')->orderBy('task_id')->get();

        $cells = [];
        $total = 0;

        foreach ($rows as $row) {
            $seconds = (int) $row->seconds;
            $cells[(string) $row->work_date][(int) $row->task_id] = $seconds;
            $total += $seconds;
        }

        return new TimesheetSummary($start->toDateString(), $end->toDateString(), $total, $cells);
    }

    private function authorize(Authenticatable $actor): void
    {
        if (! $this->access->allows($actor, Capability::Record)) {
            throw new AuthorizationException;
        }
    }
}
