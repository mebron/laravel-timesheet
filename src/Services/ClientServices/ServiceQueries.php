<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Data\Services\PortalActionItem;
use Mebron\Timesheet\Data\Services\PortalServiceView;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DeliverableKind;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleDeliverable;
use Mebron\Timesheet\Models\Services\CycleNote;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Support\HostUser;

final readonly class ServiceQueries
{
    private const EXPIRY_WINDOW_DAYS = 30;

    public function __construct(
        private ServiceAccess $access,
        private DeliverablePublisher $publisher,
        private DocumentStore $documents,
    ) {}

    /** @return Collection<int, ServiceCycle> */
    public function myWork(Authenticatable $actor): Collection
    {
        $key = $actor->getAuthIdentifier();

        return ServiceCycle::query()
            ->whereIn('status', [CycleStatus::Open->value, CycleStatus::ClosureRequested->value])
            ->whereHas('service', fn (Builder $query) => $query
                ->where(fn (Builder $inner) => $inner->where('assigned_user_id', $key)->orWhere('reviewer_user_id', $key)))
            ->with(['service.client', 'stages'])
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array{client_id?: mixed, template_id?: mixed, assigned_user_id?: mixed, status?: mixed}  $filters
     * @return Builder<ClientService>
     */
    public function forManager(Authenticatable $actor, array $filters): Builder
    {
        $this->access->authorizeManage($actor);

        $query = ClientService::query()->with(['client', 'assignee', 'reviewer'])->orderBy('id');

        foreach (['client_id', 'template_id', 'assigned_user_id', 'status'] as $column) {
            $value = $filters[$column] ?? null;

            if ($value !== null && $value !== '') {
                $query->where($column, $value instanceof \BackedEnum ? $value->value : $value);
            }
        }

        return $query;
    }

    /** @return Collection<int, AuditEvent> */
    public function changeLog(Authenticatable $actor, ClientService $service): Collection
    {
        $this->access->authorizeManage($actor);

        $cycleIds = ServiceCycle::query()->where('client_service_id', $service->getKey())->pluck('id');

        $children = fn (string $model) => $model::query()->whereIn('cycle_id', $cycleIds)->pluck('id');

        $subjects = [
            'ClientService' => [$service->getKey()],
            'ServiceCycle' => $cycleIds->all(),
            'CycleStage' => $children(CycleStage::class)->all(),
            'CycleNote' => $children(CycleNote::class)->all(),
            'CycleDeliverable' => $children(CycleDeliverable::class)->all(),
            'DocumentRequest' => $children(DocumentRequest::class)->all(),
        ];

        return AuditEvent::query()
            ->where(function (Builder $query) use ($subjects): void {
                foreach ($subjects as $type => $ids) {
                    if ($ids !== []) {
                        $query->orWhere(fn (Builder $inner) => $inner->where('subject_type', $type)->whereIn('subject_id', $ids));
                    }
                }
            })
            ->orderBy('id')
            ->get();
    }

    /** Sums all time entries on the service project; running timers are not entries yet. */
    public function hoursLogged(ClientService $service): int
    {
        return (int) TimeEntry::query()
            ->whereIn('task_id', fn ($query) => $query->select('id')->from('timesheet_tasks')->where('project_id', $service->getAttribute('project_id')))
            ->sum('duration_seconds');
    }

    /** @return list<PortalServiceView> */
    public function portalServices(Authenticatable $contact): array
    {
        $clientIds = $this->contactClientIds($contact);

        if ($clientIds === []) {
            return [];
        }

        $services = ClientService::query()
            ->whereIn('client_id', $clientIds)
            ->with(['assignee', 'cycles.stages', 'cycles.notes', 'cycles.deliverables'])
            ->orderBy('id')
            ->get();

        $views = [];

        foreach ($services as $service) {
            $views[] = $this->portalView($service);
        }

        return $views;
    }

    /** @return list<PortalActionItem> */
    public function portalActions(Authenticatable $contact, CarbonImmutable $today): array
    {
        $clientIds = $this->contactClientIds($contact);

        if ($clientIds === []) {
            return [];
        }

        $actions = [];
        $open = [CycleStatus::Open->value, CycleStatus::ClosureRequested->value];

        $services = ClientService::query()
            ->whereIn('client_id', $clientIds)
            ->where('status', ServiceStatus::Active->value)
            ->with(['cycles' => fn ($query) => $query->whereIn('status', $open), 'cycles.stages', 'cycles.documentRequests', 'cycles.deliverables'])
            ->orderBy('id')
            ->get();

        foreach ($services as $service) {
            $serviceName = (string) $service->getAttribute('name');

            foreach ($service->cycles as $cycle) {
                $due = $cycle->getAttribute('due_date');

                foreach ($cycle->documentRequests as $request) {
                    if ($request->getAttribute('status') !== DocumentRequestStatus::Requested) {
                        continue;
                    }

                    $label = (string) $request->getAttribute('label');
                    $actions[] = new PortalActionItem(
                        PortalActionItem::DOCUMENTS_REQUESTED,
                        $request->getAttribute('is_renewal') ? $label.' (update)' : $label,
                        $due,
                        $serviceName,
                    );
                }

                $approval = $cycle->stages->first(
                    fn (CycleStage $stage): bool => $stage->getAttribute('awaits_client') === AwaitsClient::Approval
                        && $stage->getAttribute('status') !== StageStatus::Done,
                );
                $draft = $cycle->deliverables
                    ->filter(fn (CycleDeliverable $file): bool => $file->getAttribute('kind') === DeliverableKind::Draft)
                    ->last();

                if ($approval !== null && $draft !== null) {
                    $actions[] = new PortalActionItem(
                        PortalActionItem::APPROVAL_PENDING,
                        'Approve draft: '.$draft->getAttribute('label'),
                        $approval->getAttribute('planned_date') ?? $due,
                        $serviceName,
                    );
                }
            }
        }

        $limit = $today->addDays(self::EXPIRY_WINDOW_DAYS)->toDateString();

        foreach ($services->groupBy('client_id') as $clientId => $clientServices) {
            $client = Client::query()->find($clientId);

            if ($client === null) {
                continue;
            }

            $serviceName = (string) $clientServices->first()?->getAttribute('name');

            foreach ($this->documents->forClient($client) as $document) {
                if ($document->expiresOn !== null && $document->expiresOn->toDateString() <= $limit) {
                    $actions[] = new PortalActionItem(PortalActionItem::DOCUMENT_EXPIRING, $document->label.' is expiring', $document->expiresOn, $serviceName);
                }
            }
        }

        return $actions;
    }

    /** @return list<int> */
    private function contactClientIds(Authenticatable $contact): array
    {
        $key = $contact->getAuthIdentifier();

        if ($key === null) {
            return [];
        }

        return array_values(array_map(
            'intval',
            DB::table('timesheet_client_contacts')->where('user_id', $key)->pluck('client_id')->all(),
        ));
    }

    private function portalView(ClientService $service): PortalServiceView
    {
        $assignee = $service->assignee;
        $cycles = [];
        $next = null;

        foreach ($service->cycles as $cycle) {
            $status = $cycle->getAttribute('status');
            $due = $cycle->getAttribute('due_date');

            if ($status !== CycleStatus::Closed && $due instanceof CarbonImmutable && ($next === null || $due->lessThan($next))) {
                $next = $due;
            }

            $cycles[] = [
                'period_label' => (string) $cycle->getAttribute('period_label'),
                'status' => $status instanceof CycleStatus ? $status->value : (string) $status,
                'due_date' => $due,
                'stages' => $cycle->stages->map(fn (CycleStage $stage): array => [
                    'name' => (string) $stage->getAttribute('name'),
                    'planned_date' => $stage->getAttribute('planned_date'),
                    'actual_date' => $stage->getAttribute('actual_date'),
                    'status' => $stage->getAttribute('status')->value,
                ])->values()->all(),
                'notes' => $cycle->notes
                    ->filter(fn (CycleNote $note): bool => (bool) $note->getAttribute('share_with_client'))
                    ->map(fn (CycleNote $note): array => [
                        'body' => (string) $note->getAttribute('body'),
                        'filing_reference' => $note->getAttribute('filing_reference'),
                        'created_at' => $note->getAttribute('created_at'),
                    ])->values()->all(),
                'files' => $cycle->deliverables
                    ->filter(fn (CycleDeliverable $file): bool => $file->getAttribute('kind') !== DeliverableKind::WorkingFile)
                    ->map(fn (CycleDeliverable $file): array => [
                        'kind' => $file->getAttribute('kind')->value,
                        'label' => (string) $file->getAttribute('label'),
                        'url' => $this->publisher->url((string) $file->getAttribute('host_reference')),
                    ])->values()->all(),
            ];
        }

        return new PortalServiceView(
            (int) $service->getKey(),
            (string) $service->getAttribute('name'),
            $assignee === null ? null : HostUser::label($assignee),
            $service->getAttribute('status')->value,
            $next,
            $cycles,
        );
    }
}
