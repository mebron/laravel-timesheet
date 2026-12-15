<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Events\Services\DocumentsRequested;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Support\Services\DueDateCalculator;
use Mebron\Timesheet\Support\Services\Period;

/**
 * Creates a work cycle for a service: due date, dated stages and document requests.
 *
 * @phpstan-type StageInput array{name: string, planned_date?: ?CarbonImmutable, offset_days?: ?int, is_filing: bool, awaits_client?: ?string}
 * @phpstan-type PlannedStage array{name: string, position: int, is_filing: bool, awaits_client: ?string, planned_date: ?CarbonImmutable}
 */
final readonly class CycleFactory
{
    /** Documents of this type never satisfy a checklist item. */
    public const string OTHER_DOCUMENT_TYPE = 'other';

    public function __construct(
        private DueDateCalculator $dueDates,
        private DocumentStore $documents,
        private Clock $clock,
    ) {}

    /** @param array<string, mixed>|null $rule */
    public function dueDate(?array $rule, Period $period, CarbonImmutable $serviceStart, ?int $fyEndMonth, ?CarbonImmutable $override = null): ?CarbonImmutable
    {
        if ($override !== null) {
            return $override->startOfDay();
        }

        return $rule === null ? null : $this->dueDates->dueDate($rule, $period, $serviceStart, $fyEndMonth);
    }

    /**
     * An explicit planned date wins over the offset from the due date (offsets need a due date).
     *
     * @param  list<StageInput>  $stages
     * @return list<PlannedStage>
     */
    public function planStages(array $stages, ?CarbonImmutable $due): array
    {
        $planned = [];

        foreach ($stages as $position => $stage) {
            $planned[] = [
                'name' => $stage['name'],
                'position' => $position,
                'is_filing' => $stage['is_filing'],
                'awaits_client' => $stage['awaits_client'] ?? null,
                'planned_date' => ($stage['planned_date'] ?? null)?->startOfDay()
                    ?? ($due === null ? null : $this->dueDates->stagePlannedDate($due, $stage['offset_days'] ?? null)),
            ];
        }

        return $planned;
    }

    /**
     * Without explicit values, the due date comes from the service's rule (or the previous cycle's
     * distance from its period end) and the stages from the template (or the previous cycle).
     *
     * @param  list<StageInput>|null  $stages
     */
    public function create(ClientService $service, Period $period, ?CarbonImmutable $dueDate = null, ?array $stages = null): ServiceCycle
    {
        return DB::transaction(function () use ($service, $period, $dueDate, $stages): ServiceCycle {
            $previous = $service->cycles()->reorder('period_start', 'desc')->first();
            $due = $dueDate?->startOfDay() ?? $this->defaultDueDate($service, $period, $previous)
                ?? throw new DomainException('due_date_required');
            $stages ??= $this->defaultStages($service, $previous);

            if ($stages === []) {
                throw new DomainException('stages_required');
            }

            $cycle = new ServiceCycle;
            $cycle->forceFill([
                'client_service_id' => $service->getKey(),
                'period_start' => $period->start->toDateString(),
                'period_end' => $period->end->toDateString(),
                'period_label' => $period->label,
                'due_date' => $due->toDateString(),
                'original_due_date' => $due->toDateString(),
                'status' => CycleStatus::Open,
            ])->save();

            foreach ($this->planStages($stages, $due) as $stage) {
                (new CycleStage)->forceFill([
                    'cycle_id' => $cycle->getKey(),
                    'name' => $stage['name'],
                    'position' => $stage['position'],
                    'is_filing' => $stage['is_filing'],
                    'awaits_client' => $stage['awaits_client'],
                    'planned_date' => $stage['planned_date']?->toDateString(),
                    'original_planned_date' => $stage['planned_date']?->toDateString(),
                    'status' => StageStatus::Pending,
                ])->save();
            }

            $this->requestDocuments($service, $cycle, $due);

            return $cycle;
        }, 3);
    }

    /** The due date create() gives the period without an explicit one: the service's rule, else the previous cycle's offset. */
    public function defaultDueDate(ClientService $service, Period $period, ?ServiceCycle $previous = null): ?CarbonImmutable
    {
        $previous ??= $service->cycles()->reorder('period_start', 'desc')->first();

        return $this->dueDate($service->getAttribute('due_rule'), $period, $service->getAttribute('start_date'), $service->getAttribute('fy_end_month'))
            ?? $this->dueFromPrevious($previous, $period);
    }

    /**
     * A request is a renewal when the client has the document on file but it is not valid at the due date.
     * The client is told about the batch as for a manual request (the event waits for the commit).
     */
    private function requestDocuments(ClientService $service, ServiceCycle $cycle, CarbonImmutable $due): void
    {
        $template = $service->template;

        if ($template === null || $template->documents->isEmpty()) {
            return;
        }

        $client = $service->client()->firstOrFail();
        $valid = [];
        $onFile = [];
        foreach ($this->documents->forClient($client) as $document) {
            if ($document->type === self::OTHER_DOCUMENT_TYPE) {
                continue;
            }

            $onFile[$document->type] = true;
            if ($document->isValidOn($due)) {
                $valid[$document->type] = true;
            }
        }

        $now = $this->clock->now()->utc();
        $ids = [];
        foreach ($template->documents as $document) {
            $type = (string) $document->getAttribute('document_type');

            if (isset($valid[$type])) {
                continue;
            }

            $request = new DocumentRequest;
            $request->forceFill([
                'cycle_id' => $cycle->getKey(),
                'document_type' => $type,
                'label' => $document->getAttribute('label'),
                'is_renewal' => isset($onFile[$type]),
                'status' => DocumentRequestStatus::Requested,
                'requested_at' => $now,
            ])->save();
            $ids[] = (int) $request->getKey();
        }

        if ($ids !== []) {
            event(new DocumentsRequested((int) $cycle->getKey(), $ids));
        }
    }

    /** @return list<StageInput> */
    private function defaultStages(ClientService $service, ?ServiceCycle $previous): array
    {
        $template = $service->template;
        $stages = [];

        if ($template !== null) {
            foreach ($template->stages as $stage) {
                $offset = $stage->getAttribute('offset_days');
                $stages[] = [
                    'name' => (string) $stage->getAttribute('name'),
                    'offset_days' => is_int($offset) ? $offset : null,
                    'is_filing' => (bool) $stage->getAttribute('is_filing'),
                    'awaits_client' => $this->awaits($stage->getAttribute('awaits_client')),
                ];
            }

            return $stages;
        }

        $previousDue = $previous?->getAttribute('original_due_date');

        foreach ($previous === null ? [] : $previous->stages as $stage) {
            $planned = $stage->getAttribute('original_planned_date');
            $stages[] = [
                'name' => (string) $stage->getAttribute('name'),
                'offset_days' => $planned instanceof CarbonImmutable && $previousDue instanceof CarbonImmutable
                    ? (int) $previousDue->diffInDays($planned, false) : null,
                'is_filing' => (bool) $stage->getAttribute('is_filing'),
                'awaits_client' => $this->awaits($stage->getAttribute('awaits_client')),
            ];
        }

        return $stages;
    }

    private function awaits(mixed $value): ?string
    {
        return $value instanceof AwaitsClient ? $value->value : null;
    }

    private function dueFromPrevious(?ServiceCycle $previous, Period $period): ?CarbonImmutable
    {
        if ($previous === null) {
            return null;
        }

        $days = (int) $previous->getAttribute('period_end')->diffInDays($previous->getAttribute('original_due_date'), false);

        return $period->end->startOfDay()->addDays($days);
    }
}
