<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Filament\Pages\TimesheetPage;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\TimeEntryService;
use Mebron\Timesheet\Services\TimerService;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

it('records and edits time through dependent Filament fields and refuses another entry id', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $actor = $fixture->employee();
        $other = $fixture->employee();
        $task = $fixture->task();
        $project = $task->project()->firstOrFail();
        $project->users()->attach([$actor->getKey(), $other->getKey()]);
        $task->users()->attach([$actor->getKey(), $other->getKey()]);
        Gate::define('timesheet.record', fn () => true);
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-01-03 08:00:00', 'UTC')));
        Filament::setCurrentPanel('staff');
        Filament::bootCurrentPanel();
        $this->actingAs($actor);

        $data = [
            'client_id' => $project->getAttribute('client_id'), 'project_id' => $project->getKey(), 'task_id' => $task->getKey(),
            'work_date' => '2026-01-03', 'duration' => '01:15', 'activity_note' => 'Synthetic note',
        ];

        $page = Livewire::test(TimesheetPage::class);
        $page->callAction('createManual', data: array_replace($data, ['duration' => '00:00']))
            ->assertHasActionErrors(['duration']);
        $page->fillForm($data)->callMountedAction()->assertHasNoActionErrors();
        $entry = TimeEntry::query()->sole();
        expect($entry->getAttribute('duration_seconds'))->toBe(4500);

        $page->callAction('editManual', arguments: ['entry' => $entry->getKey()], data: array_replace($data, ['duration' => '01:20']))
            ->assertHasNoActionErrors();
        expect($entry->fresh()->getAttribute('duration_seconds'))->toBe(4800);

        $foreign = app(TimeEntryService::class)->createManual($other, $data);
        $second = app(TimeEntryService::class)->createManual($actor, array_replace($data, ['activity_note' => '<b>Second entry</b>']));
        $page->call('changePeriod', 'day')->assertSee('timesheet-mobile-list', escape: false)
            ->mountAction('inspectCell', ['task' => $task->getKey(), 'date' => '2026-01-03'])
            ->assertActionMounted('inspectCell');
        expect($page->instance()->getMountedAction()->getModalContent()->render())
            ->toContain('Synthetic note', '&lt;b&gt;Second entry&lt;/b&gt;');

        $page->mountAction('editManual', ['entry' => $second->getKey()])->assertActionMounted('editManual');
        $page = Livewire::test(TimesheetPage::class);
        $page->mountAction('editManual', ['entry' => $foreign->getKey()])->assertNotFound();
    } finally {
        $fixture->down();
    }
});

it('rehydrates a running or stopped timer and saves its note across fresh page mounts', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $actor = $fixture->employee();
        $task = $fixture->task();
        $project = $task->project()->firstOrFail();
        $project->users()->attach($actor);
        $task->users()->attach($actor);
        Gate::define('timesheet.record', fn () => true);
        $clock = new TestClock(CarbonImmutable::parse('2026-01-03 08:00:00', 'UTC'));
        app()->instance(Clock::class, $clock);
        Filament::setCurrentPanel('staff');
        Filament::bootCurrentPanel();
        $this->actingAs($actor);

        Livewire::test(TimesheetPage::class)->callAction('startTimer', data: [
            'client_id' => $project->getAttribute('client_id'), 'project_id' => $project->getKey(), 'task_id' => $task->getKey(),
        ])->assertHasNoActionErrors();
        $operation = app(TimerService::class)->restore($actor)->getAttribute('operation_id');

        $clock->instant = $clock->instant->addSeconds(75);
        Livewire::test(TimesheetPage::class)->assertSee('00:01:15')
            ->callAction('stopTimer', arguments: ['operation' => $operation])->assertHasNoActionErrors();
        expect(TimeEntry::query()->count())->toBe(0);
        Livewire::test(TimesheetPage::class)->assertSee('Activity note pending')
            ->callAction('finalizeTimer', arguments: ['operation' => $operation], data: ['activity_note' => 'Synthetic note'])
            ->assertHasNoActionErrors();
        expect(TimeEntry::query()->sole()->getAttribute('duration_seconds'))->toBe(75);
    } finally {
        $fixture->down();
    }
});
