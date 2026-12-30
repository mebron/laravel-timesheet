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

function withCorrectionPages(Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-07-20 09:00:00', 'UTC')));
        $staff = $fixture->employee();
        $staff->forceFill(['name' => 'Aisha Staff'])->save();
        $manager = $fixture->employee();
        $manager->forceFill(['name' => 'Omar Manager'])->save();
        $task = $fixture->task();
        $task->project()->firstOrFail()->users()->attach([$staff->getKey(), $manager->getKey()]);
        $task->users()->attach($staff);
        Gate::define('timesheet.record', fn ($actor) => $actor->is($staff));
        Gate::define('timesheet.approve', fn ($actor) => $actor->is($manager));
        Gate::define('timesheet.reopen', fn ($actor) => $actor->is($manager));

        $entry = function ($owner, EntryStatus $status, EntryType $type = EntryType::Manual) use ($task): TimeEntry {
            $row = new TimeEntry;
            $row->forceFill([
                'user_id' => $owner->getKey(), 'task_id' => $task->getKey(), 'work_date' => '2026-07-20',
                'started_at' => $type === EntryType::Timer ? '2026-07-20 06:00:00' : null,
                'stopped_at' => $type === EntryType::Timer ? '2026-07-20 07:00:30' : null,
                'duration_seconds' => $type === EntryType::Timer ? 3630 : 3600,
                'activity_note' => 'Synthetic', 'entry_type' => $type, 'status' => $status,
            ])->save();

            return $row;
        };
        Filament::setCurrentPanel('staff');
        Filament::bootCurrentPanel();
        $test($staff, $manager, $entry);
    } finally {
        $fixture->down();
    }
}

it('names the employee and leaves out the reviewer\'s own submitted time', function (): void {
    withCorrectionPages(function ($staff, $manager, Closure $entry): void {
        $submitted = $entry($staff, EntryStatus::Submitted);
        $own = $entry($manager, EntryStatus::Submitted);
        $ownApproved = $entry($manager, EntryStatus::Approved);

        $this->actingAs($manager);
        Livewire::test(ReviewPage::class)->assertSee('Aisha Staff')
            ->assertCanSeeTableRecords([$submitted, $ownApproved])->assertCanNotSeeTableRecords([$own]);
    });
});

it('explains a refused selection instead of failing the page', function (): void {
    withCorrectionPages(function ($staff, $manager, Closure $entry): void {
        $submitted = $entry($staff, EntryStatus::Submitted);
        $ownApproved = $entry($manager, EntryStatus::Approved);

        $this->actingAs($manager);
        Livewire::test(ReviewPage::class)->selectTableRecords([$submitted, $ownApproved])
            ->callAction(TestAction::make('approve')->table()->bulk())
            ->assertNotified((string) __('timesheet::approval.not_allowed'));
        expect($submitted->refresh()->getAttribute('status'))->toBe(EntryStatus::Submitted);

        Livewire::test(ReviewPage::class)->selectTableRecords([$submitted])
            ->callAction(TestAction::make('approve')->table()->bulk())->assertHasNoActionErrors();
        expect($submitted->refresh()->getAttribute('status'))->toBe(EntryStatus::Approved);
    });
});

it('edits and deletes a returned timer entry from the timesheet page', function (): void {
    withCorrectionPages(function ($staff, $manager, Closure $entry): void {
        $row = $entry($staff, EntryStatus::Returned, EntryType::Timer);
        $arguments = ['entry' => $row->getKey()];

        $this->actingAs($staff);
        Livewire::test(TimesheetPage::class)
            ->mountAction('inspectCell', ['task' => $row->getAttribute('task_id'), 'date' => '2026-07-20'])
            ->assertMountedActionModalSee([(string) __('timesheet::ui.edit_time'), (string) __('timesheet::ui.delete_time')]);
        Livewire::test(TimesheetPage::class)
            ->callAction('editManual', data: ['activity_note' => 'Corrected'], arguments: $arguments)->assertHasNoActionErrors();
        expect($row->refresh()->getAttribute('activity_note'))->toBe('Corrected')
            ->and($row->getAttribute('duration_seconds'))->toBe(3630)
            ->and($row->getAttribute('work_date'))->toBe('2026-07-20');

        Livewire::test(TimesheetPage::class)
            ->callAction('editManual', data: ['duration' => '05:00'], arguments: $arguments)->assertHasActionErrors(['duration']);
        Livewire::test(TimesheetPage::class)->callAction('deleteManual', arguments: $arguments)->assertHasNoActionErrors();
        expect(TimeEntry::query()->count())->toBe(0);
    });
});
