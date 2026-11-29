<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Data\ReportFilters;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Enums\ReportGrouping;
use Mebron\Timesheet\Enums\ReportPeriod;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\ReportService;
use Mebron\Timesheet\Tests\RecordsFixture;

it('reconciles reports and drill-down across dimensions while keeping staff counts distinct and scoped', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $manager = $fixture->employee();
        $admin = $fixture->employee();
        $employee = $fixture->employee();
        $second = $fixture->employee();
        $inside = $fixture->task();
        $outside = Task::factory()->create();
        $internalProject = $inside->project()->firstOrFail();
        $externalProject = $outside->project()->firstOrFail();
        $internalProject->users()->attach($manager);

        $record = function (Task $task, $owner, string $date, int $seconds, EntryStatus $status = EntryStatus::Draft): void {
            (new TimeEntry)->forceFill([
                'user_id' => $owner->getKey(), 'task_id' => $task->getKey(), 'work_date' => $date,
                'duration_seconds' => $seconds, 'entry_type' => EntryType::Manual,
                'activity_note' => 'Synthetic activity', 'status' => $status,
            ])->save();
        };
        $record($inside, $employee, '2026-03-01', 600);
        $record($inside, $second, '2026-03-02', 660, EntryStatus::Approved);
        $record($outside, $employee, '2026-03-02', 700, EntryStatus::Approved);
        $record($outside, $second, '2026-04-01', 2000);
        Gate::define('timesheet.reports', fn ($actor) => $actor->is($manager) || $actor->is($admin));
        Gate::define('timesheet.manage', fn ($actor) => $actor->is($admin));

        $service = app(ReportService::class);
        $data = ['from' => '2026-03-01', 'to' => '2026-03-31'];
        $filter = ReportFilters::fromInput($data);
        expect(fn () => $service->entries($employee, $filter))->toThrow(AuthorizationException::class)
            ->and($service->summarize($manager, $filter, ReportGrouping::Client, ReportPeriod::Month)->totalSeconds)->toBe(1260)
            ->and($service->entries($manager, $filter, ReportGrouping::Project, $externalProject->getKey())->total())->toBe(0);

        foreach (ReportGrouping::cases() as $grouping) {
            $summary = $service->summarize($admin, $filter, $grouping, ReportPeriod::Week);
            expect($summary->totalSeconds)->toBe(1960)
                ->and($summary->internalSeconds)->toBe(1260)
                ->and($summary->externalSeconds())->toBe(700)
                ->and($summary->distinctStaff)->toBe(2)
                ->and($summary->bucketSeconds)->toBe(['2026-02-23' => 600, '2026-03-02' => 1360]);

            foreach ($summary->groups as $group) {
                $entries = $service->entries($admin, $filter, $grouping, $group->id);
                expect(array_sum(array_map(fn (TimeEntry $entry) => (int) $entry->getAttribute('duration_seconds'), $entries->items())))
                    ->toBe($group->totalSeconds);
            }
        }

        $selected = ReportFilters::fromInput($data + [
            'status' => 'approved', 'employee_id' => $second->getKey(), 'task_id' => $inside->getKey(),
            'project_id' => $internalProject->getKey(), 'client_id' => $internalProject->getAttribute('client_id'),
        ]);
        expect($service->summarize($admin, $selected, ReportGrouping::Project, ReportPeriod::Month)->totalSeconds)->toBe(660)
            ->and($service->entries($admin, $selected)->total())->toBe(1)
            ->and(fn () => ReportFilters::fromInput(['from' => '2026-03-31', 'to' => '2026-03-01']))->toThrow(ValidationException::class);
    } finally {
        $fixture->down();
    }
})->group('database');
