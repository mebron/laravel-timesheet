<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Filament\Pages\ReportsPage;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

it('filters manager reports and keeps drill-down within the visible projects', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $manager = $fixture->employee();
        $employee = $fixture->employee();
        $task = $fixture->task();
        $private = $fixture->task('PRIVATE');
        $project = $task->project()->firstOrFail();
        $project->users()->attach($manager);

        foreach ([[$task, 'Visible activity', 180], [$private, 'Private activity', 600]] as [$rowTask, $note, $duration]) {
            (new TimeEntry)->forceFill([
                'user_id' => $employee->getKey(), 'task_id' => $rowTask->getKey(), 'work_date' => '2026-01-03',
                'duration_seconds' => $duration, 'activity_note' => $note, 'entry_type' => EntryType::Manual,
                'status' => EntryStatus::Draft,
            ])->save();
        }

        Gate::define('timesheet.reports', fn ($actor) => $actor->is($manager));
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-01-10 08:00:00', 'UTC')));
        Filament::setCurrentPanel('staff');
        Filament::bootCurrentPanel();

        $this->actingAs($employee);
        Livewire::test(ReportsPage::class)->assertForbidden();
        $this->actingAs($manager);

        $page = Livewire::test(ReportsPage::class)->assertSee('00:03:00')->assertDontSee('00:10:00')
            ->call('changeGrouping', 'project')->call('changeBuckets', 'month')
            ->set('filters.from', '2026-01-03')->set('filters.to', '2026-01-03')->call('applyFilters')->assertHasNoErrors()
            ->mountAction('drillDown', ['group' => $project->getKey(), 'bucket' => '2026-01-01'])
            ->assertActionMounted('drillDown');

        expect($page->instance()->getMountedAction()->getModalContent()->render())->toContain('Visible activity')
            ->not->toContain('Private activity');
        $page->unmountAction()->mountAction('drillDown', ['group' => $private->getAttribute('project_id')]);
        expect($page->instance()->getMountedAction()->getModalContent()->render())->not->toContain('Private activity');
        $page->unmountAction()->set('filters.to', '2026-01-02')->call('applyFilters')
            ->assertHasErrors(['filters.to'])
            ->call('resetReportFilters')->assertHasNoErrors()
            ->assertSet('filters.to', '2026-01-10')
            ->assertSet('filters.status', null);
    } finally {
        $fixture->down();
    }
});
