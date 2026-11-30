<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Filament\Pages\ReviewPage;
use Mebron\Timesheet\Filament\Pages\TimesheetPage;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

it('submits an employee week and reviews only rows within the manager project scope', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $owner = $fixture->employee();
        $manager = $fixture->employee();
        $task = $fixture->task();
        $outside = $fixture->task('OUTSIDE');
        $task->project()->firstOrFail()->users()->attach($manager);

        $make = function ($rowTask, EntryStatus $state, string $note) use ($owner): TimeEntry {
            $row = new TimeEntry;
            $row->forceFill([
                'user_id' => $owner->getKey(), 'task_id' => $rowTask->getKey(),
                'work_date' => '2026-11-29', 'duration_seconds' => 60,
                'activity_note' => $note, 'entry_type' => EntryType::Manual, 'status' => $state,
            ])->save();

            return $row;
        };
        $row = $make($task, EntryStatus::Draft, 'Scoped submitted activity');
        $foreign = $make($outside, EntryStatus::Submitted, 'Private outside activity');
        Gate::define('timesheet.record', fn ($actor) => $actor->is($owner));
        Gate::define('timesheet.approve', fn ($actor) => $actor->is($manager));
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-11-29 12:00:00', 'UTC')));
        Filament::setCurrentPanel('staff');
        Filament::bootCurrentPanel();
        $this->actingAs($owner);
        Livewire::test(ReviewPage::class)->assertForbidden();
        Livewire::test(TimesheetPage::class)->callAction('submitWeek')->assertHasNoActionErrors();
        expect($row->fresh()->getAttribute('status'))->toBe(EntryStatus::Submitted);

        $this->actingAs($manager);
        Livewire::test(ReviewPage::class)->assertCanSeeTableRecords([$row])->assertCanNotSeeTableRecords([$foreign])
            ->selectTableRecords([$row])
            ->callAction(TestAction::make('approve')->table()->bulk())->assertHasNoActionErrors();
        expect($row->fresh()->getAttribute('status'))->toBe(EntryStatus::Approved)
            ->and($foreign->fresh()->getAttribute('status'))->toBe(EntryStatus::Submitted);
    } finally {
        $fixture->down();
    }
});
