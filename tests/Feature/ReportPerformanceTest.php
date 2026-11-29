<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Mebron\Timesheet\Data\ReportFilters;
use Mebron\Timesheet\Enums\ReportGrouping;
use Mebron\Timesheet\Enums\ReportPeriod;
use Mebron\Timesheet\Services\ReportService;
use Mebron\Timesheet\Tests\RecordsFixture;

it('aggregates a representative dataset with a bounded number of queries and paginated detail', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $manager = $fixture->employee();
        $people = [];
        foreach (range(1, 60) as $index) {
            $people[] = $fixture->employee()->getKey();
        }
        $rows = [];
        foreach (range(1, 6) as $project) {
            $task = $fixture->task('PROJECT-'.$project);
            if ($project <= 4) {
                $task->project()->firstOrFail()->users()->attach($manager);
            }
            foreach ($people as $person) {
                foreach (range(1, 10) as $day) {
                    $rows[] = [
                        'user_id' => $person, 'task_id' => $task->getKey(),
                        'work_date' => sprintf('2026-01-%02d', $day),
                        'duration_seconds' => 60, 'entry_type' => 'manual', 'status' => 'draft',
                        'activity_note' => 'Synthetic dataset activity',
                    ];
                }
            }
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('timesheet_entries')->insert($chunk);
        }
        Gate::define('timesheet.reports', fn ($actor) => $actor->is($manager));

        $service = app(ReportService::class);
        $filters = ReportFilters::fromInput(['from' => '2026-01-01', 'to' => '2026-01-31']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $summary = $service->summarize($manager, $filters, ReportGrouping::Project, ReportPeriod::Week);
            expect(DB::getQueryLog())->toHaveCount(1)
                ->and($summary->groups)->toHaveCount(4)
                ->and($summary->totalSeconds)->toBe(144000)
                ->and($summary->distinctStaff)->toBe(60);

            DB::flushQueryLog();
            $detail = $service->entries($manager, $filters, ReportGrouping::Project, $summary->groups[0]->id, 2);
            expect($detail->total())->toBe(600)
                ->and($detail->items())->toHaveCount(25)
                ->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(6);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    } finally {
        $fixture->down();
    }
});
