<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Mebron\Timesheet\Data\ExportSnapshot;
use Mebron\Timesheet\Data\ReportFilters;
use Mebron\Timesheet\Data\ReportGroup;
use Mebron\Timesheet\Data\ReportSummary;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Enums\ClientType;
use Mebron\Timesheet\Enums\ReportGrouping;
use Mebron\Timesheet\Enums\ReportPeriod;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Support\HostUser;
use Mebron\Timesheet\Support\WorkCalendar;
use stdClass;

final readonly class ReportService
{
    public function __construct(
        private TimesheetAccess $access,
        private HostUser $host,
        private WorkCalendar $calendar,
    ) {}

    public function canExport(Authenticatable $actor): bool
    {
        return config('timesheet.features.export') === true
            && $this->access->allows($actor, Capability::Reports)
            && $this->access->allows($actor, Capability::Export);
    }

    public function exportSnapshot(Authenticatable $actor, ReportFilters $filters, ?int $formatLimit = null): ExportSnapshot
    {
        $this->authorizeDownload($actor);
        $limit = (int) config('timesheet.export_limits.max_rows');
        if ($formatLimit !== null) {
            $limit = min($limit, $formatLimit);
        }

        $entries = $this->filtered($actor, $filters)->with(['task.project.client', 'user'])
            ->orderBy('work_date')->orderBy('id')->limit($limit + 1)->get();
        if ($entries->count() > $limit) {
            throw ValidationException::withMessages(['export' => (string) __('timesheet::reports.row_limit', ['rows' => $limit])]);
        }

        return new ExportSnapshot($filters, $entries);
    }

    /** @param list<int> $entryIds */
    public function authorizeDownload(Authenticatable $actor, array $entryIds = []): void
    {
        if (! $this->canExport($actor)) {
            throw new AuthorizationException;
        }

        foreach (array_chunk($entryIds, 500) as $ids) {
            if ($this->access->reviewEntries($actor, Capability::Reports)->whereKey($ids)->count() !== count($ids)) {
                throw new AuthorizationException;
            }
        }
    }

    public function summarize(
        Authenticatable $actor,
        ReportFilters $filters,
        ReportGrouping $grouping,
        ReportPeriod $period,
    ): ReportSummary {
        $rows = $this->filtered($actor, $filters)
            ->join('timesheet_tasks as tasks', 'tasks.id', '=', 'timesheet_entries.task_id')
            ->join('timesheet_projects as projects', 'projects.id', '=', 'tasks.project_id')
            ->join('timesheet_clients as clients', 'clients.id', '=', 'projects.client_id')
            ->select([
                'timesheet_entries.work_date', 'timesheet_entries.user_id',
                'projects.id as project_id', 'projects.name as project_name',
                'clients.id as client_id', 'clients.name as client_name', 'clients.type as client_type',
            ])
            ->selectRaw('SUM(timesheet_entries.duration_seconds) as seconds')
            ->groupBy('timesheet_entries.work_date', 'timesheet_entries.user_id', 'projects.id', 'projects.name', 'clients.id', 'clients.name', 'clients.type')
            ->toBase()->cursor();

        $totals = [];
        $allBuckets = [];
        $allWorkers = [];
        $knownBuckets = [];
        $internal = 0;
        $totalSeconds = 0;
        $weekStartsOn = (int) config('timesheet.week_starts_on');

        foreach ($rows as $row) {
            $employee = (int) $row->user_id;
            $seconds = (int) $row->seconds;
            $date = (string) $row->work_date;
            $bucket = $knownBuckets[$date] ??= $period->start($this->calendar->day($date), $weekStartsOn)->toDateString();

            [$id, $label] = match ($grouping) {
                ReportGrouping::Client => [(int) $row->client_id, (string) $row->client_name],
                ReportGrouping::Employee => [$employee, '#'.$employee],
                ReportGrouping::Project => [(int) $row->project_id, (string) $row->project_name],
            };

            $totals[$id] ??= ['label' => $label, 'seconds' => 0, 'staff' => [], 'buckets' => []];
            $totals[$id]['seconds'] += $seconds;
            $totals[$id]['staff'][$employee] = true;
            $totals[$id]['buckets'][$bucket] = ($totals[$id]['buckets'][$bucket] ?? 0) + $seconds;
            $allWorkers[$employee] = true;
            $allBuckets[$bucket] = ($allBuckets[$bucket] ?? 0) + $seconds;
            $totalSeconds += $seconds;

            if ($row->client_type === ClientType::Internal->value) {
                $internal += $seconds;
            }
        }

        $names = $grouping === ReportGrouping::Employee ? $this->employeeNames(array_keys($totals)) : [];
        $groups = [];
        foreach ($totals as $id => $data) {
            ksort($data['buckets']);
            $groups[] = new ReportGroup($id, $names[$id] ?? $data['label'], $data['seconds'], count($data['staff']), $data['buckets']);
        }

        usort($groups, fn (ReportGroup $left, ReportGroup $right): int => [$left->label, $left->id] <=> [$right->label, $right->id]);
        ksort($allBuckets);

        return new ReportSummary($groups, $allBuckets, $totalSeconds, count($allWorkers), $internal);
    }

    /** @return LengthAwarePaginator<int, TimeEntry> */
    public function entries(
        Authenticatable $actor,
        ReportFilters $filters,
        ?ReportGrouping $grouping = null,
        ?int $groupId = null,
        int $page = 1,
    ): LengthAwarePaginator {
        return $this->groupQuery($actor, $filters, $grouping, $groupId)
            ->with(['task.project.client', 'user'])->orderBy('work_date')->orderBy('id')->paginate(25, page: max(1, $page));
    }

    /** @return LengthAwarePaginator<int, stdClass> */
    public function breakdown(Authenticatable $actor, ReportFilters $filters, ReportGrouping $grouping, int $groupId, int $page = 1): LengthAwarePaginator
    {
        return $this->groupQuery($actor, $filters, $grouping, $groupId)
            ->join('timesheet_tasks as tasks', 'tasks.id', '=', 'timesheet_entries.task_id')
            ->join('timesheet_projects as projects', 'projects.id', '=', 'tasks.project_id')
            ->join('timesheet_clients as clients', 'clients.id', '=', 'projects.client_id')
            ->select([
                'clients.name as client_name', 'projects.name as project_name', 'tasks.name as task_name',
                'tasks.id as task_id', 'timesheet_entries.user_id',
            ])
            ->selectRaw('SUM(timesheet_entries.duration_seconds) as seconds')
            ->groupBy('clients.name', 'projects.name', 'tasks.name', 'tasks.id', 'timesheet_entries.user_id')
            ->orderBy('clients.name')->orderBy('projects.name')->orderBy('tasks.name')
            ->orderBy('tasks.id')->orderBy('timesheet_entries.user_id')
            ->toBase()->paginate(20, page: max(1, $page));
    }

    /** @return array<int, string> */
    public function filterOptions(Authenticatable $actor, string $dimension, string $search = '', ?int $selected = null): array
    {
        $builder = $this->access->reviewEntries($actor, Capability::Reports);

        if ($dimension === 'employee') {
            $field = 'timesheet_entries.user_id';
            if ($selected !== null || $search !== '') {
                $model = $this->host->model();
                $ids = [$selected ?? (int) $search];
                if ($selected === null && ! preg_match('/\A-?[0-9]+\z/', $search)) {
                    $ids = $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), 'name')
                        ? $model->newQuery()->whereIn($model->getQualifiedKeyName(), $builder->clone()->select($field)->distinct())
                            ->whereLike('name', '%'.$search.'%')->limit(40)->pluck($model->getKeyName())->all()
                        : [];
                }
                $builder->whereIn($field, $ids);
            }

            $ids = $builder->distinct()->orderBy($field)->limit(40)->pluck($field)->map(intval(...))->values()->all();
            $names = $this->employeeNames(array_values($ids));

            return array_combine($ids, array_map(fn (int $id): string => $names[$id] ?? '#'.$id, $ids));
        }

        $table = match ($dimension) {
            'client' => 'clients',
            'project' => 'projects',
            'task' => 'tasks',
            default => throw new InvalidArgumentException('Unknown report dimension.'),
        };

        $query = $builder->join('timesheet_tasks as tasks', 'tasks.id', '=', 'timesheet_entries.task_id')
            ->join('timesheet_projects as projects', 'projects.id', '=', 'tasks.project_id')
            ->join('timesheet_clients as clients', 'clients.id', '=', 'projects.client_id');

        if ($selected !== null) {
            $query->where($table.'.id', $selected);
        } else {
            $query->whereLike($table.'.name', '%'.$search.'%');
        }

        $options = [];
        foreach ($query->toBase()->distinct()->orderBy($table.'.name')->orderBy($table.'.id')->limit(40)
            ->pluck($table.'.name', $table.'.id') as $key => $name) {
            $options[(int) $key] = (string) $name;
        }

        return $options;
    }

    /** @return Builder<TimeEntry> */
    private function groupQuery(Authenticatable $actor, ReportFilters $filters, ?ReportGrouping $grouping, ?int $groupId): Builder
    {
        $query = $this->filtered($actor, $filters);

        if ($grouping === null || $groupId === null) {
            return $query;
        }

        return match ($grouping) {
            ReportGrouping::Client => $query->whereHas('task.project', fn (Builder $project) => $project->where('client_id', $groupId)),
            ReportGrouping::Employee => $query->where('timesheet_entries.user_id', $groupId),
            ReportGrouping::Project => $query->whereHas('task', fn (Builder $task) => $task->where('project_id', $groupId)),
        };
    }

    /** @return Builder<TimeEntry> */
    private function filtered(Authenticatable $actor, ReportFilters $filters): Builder
    {
        $query = $this->access->reviewEntries($actor, Capability::Reports)
            ->whereBetween('timesheet_entries.work_date', [$filters->from, $filters->to]);

        if ($filters->employeeId !== null) {
            $query->where('timesheet_entries.user_id', $filters->employeeId);
        }
        if ($filters->status !== null) {
            $query->where('timesheet_entries.status', $filters->status->value);
        }
        if ($filters->taskId !== null) {
            $query->where('timesheet_entries.task_id', $filters->taskId);
        }
        if ($filters->projectId !== null) {
            $query->whereHas('task', fn (Builder $task) => $task->where('project_id', $filters->projectId));
        }
        if ($filters->clientId !== null) {
            $query->whereHas('task.project', fn (Builder $project) => $project->where('client_id', $filters->clientId));
        }

        return $query;
    }

    /** @param list<int> $ids
     * @return array<int, string>
     */
    private function employeeNames(array $ids): array
    {
        $names = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->host->model()->newQuery()->whereKey($chunk)->get() as $employee) {
                $name = $employee->getAttributes()['name'] ?? null;
                if (is_string($name) && $name !== '') {
                    $names[(int) $employee->getKey()] = $name;
                }
            }
        }

        return $names;
    }
}
