<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Support\Services\OrgToday;
use Mebron\Timesheet\Support\Services\Period;
use Mebron\Timesheet\Support\Services\PeriodCalculator;
use Throwable;

/** Creates the work cycles that have fallen due for active recurring services. */
final readonly class CycleGenerator
{
    public function __construct(
        private CycleFactory $cycles,
        private PeriodCalculator $periods,
    ) {}

    /**
     * Returns the number of cycles created. A service that missed several periods catches up on them.
     * Each service runs in isolation: a failure is reported, passed to $onFailure, and the next service runs.
     *
     * @param  (Closure(ClientService, Throwable): void)|null  $onFailure
     */
    public function generate(CarbonImmutable $today, ?Closure $onFailure = null): int
    {
        $created = 0;

        $services = ClientService::query()
            ->where('status', ServiceStatus::Active->value)
            ->where('frequency', '!=', Frequency::OneOff->value)
            ->orderBy('id');

        foreach ($services->lazyById() as $service) {
            try {
                $created += $this->catchUp($service, $today);
            } catch (Throwable $e) {
                report($e);

                if ($onFailure !== null) {
                    $onFailure($service, $e);
                }
            }
        }

        return $created;
    }

    private function catchUp(ClientService $service, CarbonImmutable $today): int
    {
        $frequency = $service->getAttribute('frequency');
        $end = $service->getAttribute('end_date');
        $created = 0;

        $latest = $service->cycles()->reorder('period_start', 'desc')->first();
        $period = $latest === null ? null : new Period(
            $latest->getAttribute('period_start'),
            $latest->getAttribute('period_end'),
            (string) $latest->getAttribute('period_label'),
        );

        // Periods that fell due before onboarding are assumed handled outside the system: no back-fill.
        $createdAt = $service->getAttribute('created_at');
        $onboardedOn = $createdAt instanceof CarbonImmutable ? OrgToday::of($createdAt)->toDateString() : null;

        while ($period !== null && ($next = $this->periods->next($frequency, $period)) !== null) {
            if ($next->start->greaterThan($today) || ($end !== null && $next->start->greaterThan($end))) {
                break;
            }

            $due = $onboardedOn === null ? null : $this->cycles->defaultDueDate($service, $next);

            if ($due !== null && $due->toDateString() < $onboardedOn) {
                $period = $next;

                continue;
            }

            try {
                $this->cycles->create($service, $next);
                $created++;
            } catch (UniqueConstraintViolationException) {
                // Another run already created this period; carry on from it.
            }

            $period = $next;
        }

        return $created;
    }
}
