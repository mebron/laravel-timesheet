<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Data\Services\ClientDocumentData;
use Mebron\Timesheet\Data\Services\ServiceReportFilters;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Enums\Services\ServiceReport;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Exports\Services\ServiceReportDownload;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\ClientServices\ServiceReportService;
use Mebron\Timesheet\Support\HostUser;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

final class ReportsFakeStore implements DocumentStore
{
    /** @var list<ClientDocumentData> */
    public array $docs = [];

    public function types(): array
    {
        return [];
    }

    public function forClient(Client $client): array
    {
        return $this->docs;
    }

    public function store(Client $client, string $type, UploadedFile $file, ?CarbonImmutable $expiresOn, Authenticatable $actor): string
    {
        return 'x';
    }
}

function withReportsFixture(Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $store = new ReportsFakeStore;
        app()->instance(DocumentStore::class, $store);
        $reporter = $fixture->employee();
        $staff = $fixture->employee();
        $other = $fixture->employee();
        Gate::define('timesheet.services.reports', fn ($actor) => $actor->is($reporter));
        $test($fixture, $reporter, $staff, $other, $store);
    } finally {
        $fixture->down();
    }
}

function reportService(object $staff, array $attributes = []): ClientService
{
    return ClientService::factory()->create(array_merge(['assigned_user_id' => $staff->getKey(), 'name' => 'GST'], $attributes));
}

function reportCycle(ClientService $service, string $due, array $attributes = []): ServiceCycle
{
    static $n = 0;
    $n++;

    return ServiceCycle::factory()->create(array_merge([
        'client_service_id' => $service->getKey(),
        'period_start' => CarbonImmutable::parse('2020-01-01', 'UTC')->addMonths($n)->toDateString(),
        'due_date' => $due,
        'original_due_date' => $due,
        'period_label' => 'P'.$n,
    ], $attributes));
}

it('computes dashboard counts', function (): void {
    withReportsFixture(function ($fixture, $reporter, $staff): void {
        $service = reportService($staff);
        reportCycle($service, '2026-07-10');
        reportCycle($service, '2026-07-20');
        $waiting = reportCycle($service, '2026-09-01');
        reportCycle($service, '2026-07-01', ['status' => CycleStatus::Closed]);
        (new DocumentRequest)->forceFill([
            'cycle_id' => $waiting->getKey(), 'document_type' => 'bank', 'label' => 'Bank', 'status' => DocumentRequestStatus::Requested, 'requested_at' => now(),
        ])->save();
        $stageCycle = reportCycle($service, '2026-10-01');
        CycleStage::factory()->create(['cycle_id' => $stageCycle->getKey(), 'awaits_client' => AwaitsClient::Information, 'status' => StageStatus::InProgress]);
        app(DocumentStore::class)->docs = [
            new ClientDocumentData('a', 'pan', 'PAN', CarbonImmutable::parse('2026-07-30', 'UTC'), null),
            new ClientDocumentData('b', 'pan', 'Old', CarbonImmutable::parse('2027-01-01', 'UTC'), null),
        ];

        $dashboard = app(ServiceReportService::class)->dashboard($reporter, CarbonImmutable::parse('2026-07-15', 'UTC'));

        expect($dashboard['overdue'])->toBe(1)
            ->and($dashboard['due_7'])->toBe(1)
            ->and($dashboard['awaiting_client'])->toBe(2)
            ->and($dashboard['docs_expiring_30'])->toBe(1)
            ->and($dashboard['open_by_staff'])->toBe([HostUser::label($staff) => 4]);
    });
});

it('counts a delayed stage awaiting the client but not a finished one', function (): void {
    withReportsFixture(function ($fixture, $reporter, $staff): void {
        $service = reportService($staff);
        $delayed = reportCycle($service, '2026-10-01');
        CycleStage::factory()->create(['cycle_id' => $delayed->getKey(), 'awaits_client' => AwaitsClient::Information, 'status' => StageStatus::Delayed]);
        $finished = reportCycle($service, '2026-10-01');
        CycleStage::factory()->create(['cycle_id' => $finished->getKey(), 'awaits_client' => AwaitsClient::Information, 'status' => StageStatus::Delayed, 'actual_date' => '2026-07-14']);

        $dashboard = app(ServiceReportService::class)->dashboard($reporter, CarbonImmutable::parse('2026-07-15', 'UTC'));

        expect($dashboard['awaiting_client'])->toBe(1);
    });
});

it('counts a cycle due in five days', function (): void {
    withReportsFixture(function ($fixture, $reporter, $staff): void {
        $service = reportService($staff);
        reportCycle($service, '2026-07-20');
        reportCycle($service, '2026-07-10');

        $dashboard = app(ServiceReportService::class)->dashboard($reporter, CarbonImmutable::parse('2026-07-15', 'UTC'));

        expect($dashboard['overdue'])->toBe(1)->and($dashboard['due_7'])->toBe(1);
    });
});

it('reports delay against the original planned date', function (): void {
    withReportsFixture(function ($fixture, $reporter, $staff): void {
        $cycle = reportCycle(reportService($staff), '2026-07-30');
        CycleStage::factory()->create([
            'cycle_id' => $cycle->getKey(), 'name' => 'Prepare', 'original_planned_date' => '2026-07-10', 'planned_date' => '2026-07-14',
            'actual_date' => '2026-07-16', 'status' => StageStatus::Done, 'delay_reason' => 'workload', 'delay_explanation' => 'Busy',
        ]);

        $report = app(ServiceReportService::class)->rows($reporter, ServiceReport::Delay, ServiceReportFilters::fromArray([]));

        expect($report['columns'])->toBe(['Client', 'Service', 'Period', 'Stage', 'Original planned', 'Planned', 'Actual', 'Days late', 'Reason', 'Explanation'])
            ->and($report['rows'])->toHaveCount(1)
            ->and($report['rows'][0][3])->toBe('Prepare')
            ->and($report['rows'][0][4])->toBe('2026-07-10')
            ->and($report['rows'][0][5])->toBe('2026-07-14')
            ->and($report['rows'][0][6])->toBe('2026-07-16')
            ->and($report['rows'][0][7])->toBe(6)
            ->and($report['rows'][0][8])->toBe('workload');
    });
});

it('computes on-time percentage', function (): void {
    withReportsFixture(function ($fixture, $reporter, $staff): void {
        $service = reportService($staff);
        foreach ([['2026-07-10', '2026-07-09'], ['2026-07-10', '2026-07-12']] as [$due, $actual]) {
            $cycle = reportCycle($service, $due, ['status' => CycleStatus::Closed]);
            CycleStage::factory()->create(['cycle_id' => $cycle->getKey(), 'is_filing' => true, 'actual_date' => $actual, 'status' => StageStatus::Done]);
        }
        reportCycle($service, '2026-07-10', ['status' => CycleStatus::Closed]);

        $report = app(ServiceReportService::class)->rows($reporter, ServiceReport::OnTime, ServiceReportFilters::fromArray([]));

        expect($report['columns'])->toBe(['Staff', 'Service', 'Closed cycles', 'On time', '%'])
            ->and($report['rows'])->toBe([[HostUser::label($staff), 'GST', 2, 1, 50.0]]);
    });
});

it('builds the remaining reports', function (): void {
    withReportsFixture(function ($fixture, $reporter, $staff, $other, $store): void {
        $service = reportService($staff, ['start_date' => '2026-03-01']);
        $cycle = reportCycle($service, '2026-07-20');
        CycleStage::factory()->create(['cycle_id' => $cycle->getKey(), 'status' => StageStatus::Delayed]);
        $task = new Task;
        $task->forceFill(['name' => 'T', 'code' => 'T1']);
        $service->project->tasks()->save($task);
        (new TimeEntry)->forceFill([
            'user_id' => $staff->getKey(), 'task_id' => $task->getKey(), 'work_date' => '2026-07-01',
            'duration_seconds' => 3600, 'activity_note' => 'x', 'entry_type' => 'manual', 'status' => EntryStatus::Approved,
        ])->save();
        (new TimeEntry)->forceFill([
            'user_id' => $staff->getKey(), 'task_id' => $task->getKey(), 'work_date' => '2026-07-02',
            'duration_seconds' => 1800, 'activity_note' => 'x', 'entry_type' => 'manual', 'status' => EntryStatus::Approved,
        ])->save();
        $store->docs = [new ClientDocumentData('a', 'pan', 'PAN', CarbonImmutable::parse('2026-07-30', 'UTC'), null)];
        $reports = app(ServiceReportService::class);
        $none = ServiceReportFilters::fromArray([]);

        $calendar = $reports->rows($reporter, ServiceReport::ComplianceCalendar, $none);
        $workload = $reports->rows($reporter, ServiceReport::StaffWorkload, $none);
        $register = $reports->rows($reporter, ServiceReport::ClientRegister, ServiceReportFilters::fromArray(['from' => '2026-03-01', 'to' => '2026-03-31']));
        $emptyRegister = $reports->rows($reporter, ServiceReport::ClientRegister, ServiceReportFilters::fromArray(['from' => '2026-04-01', 'to' => '2026-04-30']));
        $firstDay = $reports->rows($reporter, ServiceReport::StaffWorkload, ServiceReportFilters::fromArray(['from' => '2026-07-01', 'to' => '2026-07-01']));
        $expiry = $reports->rows($reporter, ServiceReport::DocumentExpiry, $none);

        expect($calendar['columns'])->toBe(['Due date', 'Client', 'Service', 'Period', 'Staff', 'Status'])
            ->and($calendar['rows'][0][0])->toBe('2026-07-20')
            ->and($workload['rows'])->toBe([[HostUser::label($staff), 1, 1, 0, 1.5]])
            ->and($firstDay['rows'][0][4])->toBe(1.0)
            ->and($register['rows'])->toHaveCount(1)
            ->and($register['rows'][0][6])->toBe('2026-03-01')
            ->and($emptyRegister['rows'])->toBe([])
            ->and($expiry['columns'])->toBe(['Client', 'Document', 'Expires on', 'Days left'])
            ->and($expiry['rows'][0][1])->toBe('PAN')
            ->and($expiry['rows'][0][2])->toBe('2026-07-30');
    });
});

it('denies non reporters and rejects oversized ranges', function (): void {
    withReportsFixture(function ($fixture, $reporter, $staff, $other): void {
        $reports = app(ServiceReportService::class);

        expect(fn () => $reports->rows($other, ServiceReport::Delay, ServiceReportFilters::fromArray([])))->toThrow(AuthorizationException::class)
            ->and(fn () => $reports->dashboard($other, CarbonImmutable::parse('2026-07-15', 'UTC')))->toThrow(AuthorizationException::class)
            ->and(fn () => app(ServiceReportDownload::class)->xlsx($other, ServiceReport::Delay, ServiceReportFilters::fromArray([])))->toThrow(AuthorizationException::class)
            ->and(fn () => ServiceReportFilters::fromArray(['from' => '2024-01-01', 'to' => '2026-01-01']))->toThrow(ValidationException::class);
    });
});

it('streams an xlsx and a pdf with a header row', function (): void {
    withReportsFixture(function ($fixture, $reporter, $staff): void {
        reportCycle(reportService($staff), '2026-07-20');
        $download = app(ServiceReportDownload::class);
        $filters = ServiceReportFilters::fromArray([]);

        $response = $download->xlsx($reporter, ServiceReport::ComplianceCalendar, $filters);
        ob_start();
        try {
            $response->sendContent();
            $binary = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $path = tempnam(sys_get_temp_dir(), 'sr');
        file_put_contents($path, $binary);
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($path);

        expect($binary)->toStartWith('PK')
            ->and($sheet)->toContain('Due date', 'Client', '2026-07-20');

        ob_start();
        try {
            $download->pdf($reporter, ServiceReport::ComplianceCalendar, $filters)->sendContent();
            expect(ob_get_contents())->toStartWith('%PDF');
        } finally {
            ob_end_clean();
        }

        config()->set('timesheet.export_limits.max_rows', 0);
        expect(fn () => $download->xlsx($reporter, ServiceReport::ComplianceCalendar, $filters))->toThrow(ValidationException::class);
    });
});

it('credits workload hours to the person who logged them', function (): void {
    withReportsFixture(function ($fixture, $reporter, $staff, $other): void {
        $staff->forceFill(['name' => 'Aisha'])->save();
        $other->forceFill(['name' => 'Omar'])->save();
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-07-15 09:00:00', 'UTC')));
        $service = reportService($staff);
        reportCycle($service, '2026-07-20');
        $task = new Task;
        $task->forceFill(['name' => 'T', 'code' => 'T1']);
        $service->project->tasks()->save($task);
        foreach ([[$staff, 1800], [$other, 3600]] as [$person, $seconds]) {
            (new TimeEntry)->forceFill([
                'user_id' => $person->getKey(), 'task_id' => $task->getKey(), 'work_date' => '2026-07-01',
                'duration_seconds' => $seconds, 'activity_note' => 'x', 'entry_type' => 'manual', 'status' => EntryStatus::Approved,
            ])->save();
        }
        $rows = fn (array $filters): array => app(ServiceReportService::class)
            ->rows($reporter, ServiceReport::StaffWorkload, ServiceReportFilters::fromArray($filters))['rows'];

        expect($rows([]))->toBe([['Aisha', 1, 0, 1, 0.5], ['Omar', 0, 0, 0, 1.0]])
            ->and($rows(['assignedUserId' => $other->getKey()]))->toBe([['Omar', 0, 0, 0, 1.0]])
            ->and($rows(['assignedUserId' => $staff->getKey()]))->toBe([['Aisha', 1, 0, 1, 0.5]]);
    });
});
