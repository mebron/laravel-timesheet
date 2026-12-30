<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Contracts\Services\BatchDocumentStore;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Data\Services\ClientDocumentData;
use Mebron\Timesheet\Data\Services\ServiceReportFilters;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Enums\Services\ServiceReport;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Support\HostUser;
use Mebron\Timesheet\Support\Services\OrgToday;
use RuntimeException;

final readonly class ServiceReportService
{
    private const EXPIRY_WINDOW_DAYS = 30;

    private const SOON_DAYS = 7;

    public function __construct(
        private ServiceAccess $access,
        private DocumentStore $documents,
        private Clock $clock,
    ) {}

    /** @return array{overdue: int, due_7: int, awaiting_client: int, docs_expiring_30: int, open_by_staff: array<string, int>} */
    public function dashboard(Authenticatable $actor, CarbonImmutable $today): array
    {
        $this->authorize($actor);

        $day = $today->toDateString();
        $soon = $today->addDays(self::SOON_DAYS)->toDateString();
        $open = fn () => ServiceCycle::query()->whereIn('status', $this->openStatuses());

        $awaiting = $open()->where(fn (Builder $query) => $query
            ->whereHas('documentRequests', fn (Builder $requests) => $requests->where('status', DocumentRequestStatus::Requested->value))
            ->orWhereHas('stages', fn (Builder $stages) => CycleStage::whereWaitingOnClient($stages)))->count();

        $counts = ServiceCycle::query()
            ->join('timesheet_client_services', 'timesheet_client_services.id', '=', 'timesheet_service_cycles.client_service_id')
            ->whereIn('timesheet_service_cycles.status', $this->openStatuses())
            ->groupBy('timesheet_client_services.assigned_user_id')
            ->selectRaw('timesheet_client_services.assigned_user_id as staff_id, count(*) as total')
            ->pluck('total', 'staff_id');
        $users = $this->host()->newQuery()->whereKey($counts->keys()->all())->get()->keyBy(fn ($user) => (string) $user->getKey());
        $byStaff = [];

        foreach ($counts as $staffId => $total) {
            $user = $users->get((string) $staffId);
            $label = $user === null ? '#'.$staffId : HostUser::label($user);
            $byStaff[$label] = ($byStaff[$label] ?? 0) + (int) $total;
        }

        ksort($byStaff);

        $limit = $today->addDays(self::EXPIRY_WINDOW_DAYS)->toDateString();
        $expiring = 0;

        foreach ($this->clientDocuments($this->clients(ServiceReportFilters::none())) as $documents) {
            foreach ($documents as $document) {
                $expires = $document->expiresOn?->toDateString();

                if ($expires !== null && $expires >= $day && $expires <= $limit) {
                    $expiring++;
                }
            }
        }

        return [
            'overdue' => $open()->where('due_date', '<', $day)->count(),
            'due_7' => $open()->whereBetween('due_date', [$day, $soon])->count(),
            'awaiting_client' => $awaiting,
            'docs_expiring_30' => $expiring,
            'open_by_staff' => $byStaff,
        ];
    }

    /** @return array{columns: list<string>, rows: list<list<scalar|null>>} */
    public function rows(Authenticatable $actor, ServiceReport $report, ServiceReportFilters $f): array
    {
        $this->authorize($actor);
        $today = OrgToday::from($this->clock);

        return match ($report) {
            ServiceReport::ComplianceCalendar => $this->complianceCalendar($f),
            ServiceReport::Delay => $this->delay($f, $today),
            ServiceReport::StaffWorkload => $this->staffWorkload($f, $today),
            ServiceReport::ClientRegister => $this->clientRegister($f),
            ServiceReport::DocumentExpiry => $this->documentExpiry($f, $today),
            ServiceReport::OnTime => $this->onTime($f),
        };
    }

    /** @return array{columns: list<string>, rows: list<list<scalar|null>>} */
    private function complianceCalendar(ServiceReportFilters $f): array
    {
        $rows = [];

        foreach ($this->cycles($f)->orderBy('due_date')->orderBy('id')->get() as $cycle) {
            $service = $this->serviceOf($cycle);
            $rows[] = [
                $this->date($cycle->getAttribute('due_date')),
                $this->clientName($service),
                (string) $service->getAttribute('name'),
                (string) $cycle->getAttribute('period_label'),
                $this->staff($service),
                $cycle->getAttribute('status')->value,
            ];
        }

        return ['columns' => ['Due date', 'Client', 'Service', 'Period', 'Staff', 'Status'], 'rows' => $rows];
    }

    /** @return array{columns: list<string>, rows: list<list<scalar|null>>} */
    private function delay(ServiceReportFilters $f, CarbonImmutable $today): array
    {
        $rows = [];
        $cycles = $this->cycles($f)->with('stages')->orderBy('due_date')->orderBy('id')->get();

        foreach ($cycles as $cycle) {
            $service = $this->serviceOf($cycle);

            foreach ($cycle->stages as $stage) {
                $baseline = $stage->getAttribute('original_planned_date') ?? $stage->getAttribute('planned_date');

                if ($baseline === null) {
                    continue;
                }

                $actual = $stage->getAttribute('actual_date');
                $end = $actual ?? $today;
                $late = max(0, (int) $baseline->startOfDay()->diffInDays($end->startOfDay(), false));

                if ($late === 0 && $stage->getAttribute('status') !== StageStatus::Delayed) {
                    continue;
                }

                $rows[] = [
                    $this->clientName($service),
                    (string) $service->getAttribute('name'),
                    (string) $cycle->getAttribute('period_label'),
                    (string) $stage->getAttribute('name'),
                    $this->date($stage->getAttribute('original_planned_date')),
                    $this->date($stage->getAttribute('planned_date')),
                    $this->date($actual),
                    $late,
                    $stage->getAttribute('delay_reason')?->value,
                    $stage->getAttribute('delay_explanation'),
                ];
            }
        }

        return [
            'columns' => ['Client', 'Service', 'Period', 'Stage', 'Original planned', 'Planned', 'Actual', 'Days late', 'Reason', 'Explanation'],
            'rows' => $rows,
        ];
    }

    /** @return array{columns: list<string>, rows: list<list<scalar|null>>} */
    private function staffWorkload(ServiceReportFilters $f, CarbonImmutable $today): array
    {
        $services = $this->services($f)->with('assignee')->get();
        $day = $today->toDateString();
        $soon = $today->addDays(self::SOON_DAYS)->toDateString();
        $labels = [];
        $open = [];
        $delayed = [];
        $upcoming = [];
        $seconds = [];

        foreach ($services->groupBy('assigned_user_id') as $staffId => $group) {
            $key = (int) $staffId;
            $labels[$key] = $this->staff($group->first() ?? throw new RuntimeException('Empty service group.'));
            $open[$key] = $delayed[$key] = $upcoming[$key] = $seconds[$key] = 0;
        }

        $cycles = ServiceCycle::query()
            ->whereIn('client_service_id', $services->modelKeys())
            ->whereIn('status', $this->openStatuses())
            ->withCount(['stages as delayed_stages' => fn (Builder $query) => $query->where('status', StageStatus::Delayed->value)])
            ->get();
        $owner = $services->pluck('assigned_user_id', 'id');

        foreach ($cycles as $cycle) {
            $staffId = (int) $owner->get($cycle->getAttribute('client_service_id'));
            $due = (string) $this->date($cycle->getAttribute('due_date'));
            $open[$staffId]++;
            $delayed[$staffId] += (int) $cycle->getAttribute('delayed_stages');

            if ($due >= $day && $due <= $soon) {
                $upcoming[$staffId]++;
            }
        }

        $hours = DB::table('timesheet_entries as e')
            ->join('timesheet_tasks as t', 't.id', '=', 'e.task_id')
            ->whereIn('t.project_id', $this->services($f, anyAssignee: true)->select('project_id'))
            ->when($f->assignedUserId, fn ($query, $id) => $query->where('e.user_id', $id))
            ->when($f->from, fn ($query, $from) => $query->where('e.work_date', '>=', $from))
            ->when($f->to, fn ($query, $to) => $query->where('e.work_date', '<=', $to))
            ->groupBy('e.user_id')
            ->selectRaw('e.user_id as staff_id, sum(e.duration_seconds) as seconds')
            ->pluck('seconds', 'staff_id');

        $others = app(HostUser::class)->model()->newQuery()->whereKey($hours->keys()->diff(array_keys($labels))->all())->get();

        // Hours belong to whoever logged them, including reviewers and earlier assignees.
        foreach ($hours as $staffId => $total) {
            $key = (int) $staffId;
            if (! isset($labels[$key])) {
                $user = $others->find($key);
                $labels[$key] = $user === null ? '#'.$key : HostUser::label($user);
                $open[$key] = $delayed[$key] = $upcoming[$key] = 0;
            }
            $seconds[$key] = (int) $total;
        }

        asort($labels);
        $rows = [];

        foreach ($labels as $staffId => $label) {
            $rows[] = [$label, $open[$staffId], $delayed[$staffId], $upcoming[$staffId], round($seconds[$staffId] / 3600, 2)];
        }

        return [
            'columns' => ['Staff', 'Open cycles', 'Delayed stages', 'Due in 7 days', 'Hours logged'],
            'rows' => $rows,
        ];
    }

    /** @return array{columns: list<string>, rows: list<list<scalar|null>>} */
    private function clientRegister(ServiceReportFilters $f): array
    {
        $query = $this->services($f)->with(['client', 'assignee', 'reviewer'])->orderBy('id');
        $query->when($f->from, fn ($q, $from) => $q->where('start_date', '>=', $from))
            ->when($f->to, fn ($q, $to) => $q->where('start_date', '<=', $to));
        $rows = [];

        foreach ($query->get() as $service) {
            $rows[] = [
                $this->clientName($service),
                (string) $service->getAttribute('name'),
                $service->getAttribute('frequency')->value,
                $this->staff($service),
                $service->reviewer === null ? null : HostUser::label($service->reviewer),
                $service->getAttribute('status')->value,
                $this->date($service->getAttribute('start_date')),
                $this->date($service->getAttribute('end_date')),
            ];
        }

        return ['columns' => ['Client', 'Service', 'Frequency', 'Staff', 'Reviewer', 'Status', 'Start', 'End'], 'rows' => $rows];
    }

    /** @return array{columns: list<string>, rows: list<list<scalar|null>>} */
    private function documentExpiry(ServiceReportFilters $f, CarbonImmutable $today): array
    {
        $found = [];
        $clients = $this->clients($f);
        $documents = $this->clientDocuments($clients);

        foreach ($clients as $client) {
            foreach ($documents[(int) $client->getKey()] ?? [] as $document) {
                $expires = $document->expiresOn?->startOfDay();

                if ($expires === null
                    || ($f->from !== null && $expires->toDateString() < $f->from)
                    || ($f->to !== null && $expires->toDateString() > $f->to)) {
                    continue;
                }

                $found[] = [
                    (string) $client->getAttribute('name'),
                    $document->label,
                    $expires->toDateString(),
                    (int) $today->startOfDay()->diffInDays($expires, false),
                ];
            }
        }

        usort($found, fn (array $a, array $b): int => [$a[2], $a[0]] <=> [$b[2], $b[0]]);

        return ['columns' => ['Client', 'Document', 'Expires on', 'Days left'], 'rows' => $found];
    }

    /** @return array{columns: list<string>, rows: list<list<scalar|null>>} */
    private function onTime(ServiceReportFilters $f): array
    {
        $cycles = $this->cycles($f, [CycleStatus::Closed->value])
            ->with(['stages' => fn ($query) => $query->where('is_filing', true)->whereNotNull('actual_date')->orderBy('position')])
            ->get();
        $groups = [];

        foreach ($cycles as $cycle) {
            $filing = $cycle->stages->first();

            if ($filing === null) {
                continue;
            }

            $service = $this->serviceOf($cycle);
            $key = (int) $service->getKey();
            $groups[$key] ??= ['staff' => $this->staff($service), 'service' => (string) $service->getAttribute('name'), 'closed' => 0, 'on_time' => 0];
            $groups[$key]['closed']++;

            if ($this->date($filing->getAttribute('actual_date')) <= $this->date($cycle->getAttribute('due_date'))) {
                $groups[$key]['on_time']++;
            }
        }

        usort($groups, fn (array $a, array $b): int => [$a['staff'], $a['service']] <=> [$b['staff'], $b['service']]);

        return [
            'columns' => ['Staff', 'Service', 'Closed cycles', 'On time', '%'],
            'rows' => array_map(fn (array $g): array => [
                $g['staff'], $g['service'], $g['closed'], $g['on_time'], round($g['on_time'] / $g['closed'] * 100, 1),
            ], $groups),
        ];
    }

    /**
     * @param  list<string>|null  $statuses
     * @return Builder<ServiceCycle>
     */
    private function cycles(ServiceReportFilters $f, ?array $statuses = null): Builder
    {
        return ServiceCycle::query()
            ->with(['service.client', 'service.assignee'])
            ->whereIn('client_service_id', $this->services($f)->select('id'))
            ->when($statuses, fn (Builder $query, array $in) => $query->whereIn('status', $in))
            ->when($f->from, fn (Builder $query, string $from) => $query->where('due_date', '>=', $from))
            ->when($f->to, fn (Builder $query, string $to) => $query->where('due_date', '<=', $to));
    }

    /** @return Builder<ClientService> */
    private function services(ServiceReportFilters $f, bool $anyAssignee = false): Builder
    {
        return ClientService::query()
            ->when($f->templateId, fn (Builder $query, int $id) => $query->where('template_id', $id))
            ->when($anyAssignee ? null : $f->assignedUserId, fn (Builder $query, int $id) => $query->where('assigned_user_id', $id))
            ->when($f->clientId, fn (Builder $query, int $id) => $query->where('client_id', $id));
    }

    /** @return Collection<int, Client> */
    private function clients(ServiceReportFilters $f): Collection
    {
        return Client::query()
            ->whereIn('id', $this->services($f)->select('client_id'))
            ->orderBy('name')->orderBy('id')
            ->get();
    }

    /**
     * Stores that support it are asked once for every client instead of once per client.
     *
     * @param  Collection<int, Client>  $clients
     * @return array<int, list<ClientDocumentData>>
     */
    private function clientDocuments(Collection $clients): array
    {
        if ($this->documents instanceof BatchDocumentStore) {
            return $this->documents->forClients(array_values($clients->all()));
        }

        $documents = [];

        foreach ($clients as $client) {
            $documents[(int) $client->getKey()] = $this->documents->forClient($client);
        }

        return $documents;
    }

    private function serviceOf(ServiceCycle $cycle): ClientService
    {
        return $cycle->service ?? throw new RuntimeException('Cycle without a service.');
    }

    private function clientName(ClientService $service): string
    {
        return (string) $service->client?->getAttribute('name');
    }

    private function staff(ClientService $service): string
    {
        $assignee = $service->assignee;

        return $assignee === null ? '#'.$service->getAttribute('assigned_user_id') : HostUser::label($assignee);
    }

    private function date(mixed $value): ?string
    {
        return $value instanceof CarbonImmutable ? $value->toDateString() : null;
    }

    /** @return list<string> */
    private function openStatuses(): array
    {
        return [CycleStatus::Open->value, CycleStatus::ClosureRequested->value];
    }

    private function host(): Model
    {
        return app(HostUser::class)->model();
    }

    private function authorize(Authenticatable $actor): void
    {
        if (! $this->access->canReport($actor)) {
            throw new AuthorizationException;
        }
    }
}
