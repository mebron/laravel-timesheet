<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Policies\TimeEntryPolicy;
use Mebron\Timesheet\Services\TimesheetAccess;
use Mebron\Timesheet\Tests\RecordsFixture;

it('requires explicit capabilities and scopes recording and review to the actor', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $owner = $fixture->employee();
        $manager = $fixture->employee();
        $admin = $fixture->employee();
        $task = $fixture->task();
        $otherTask = $fixture->task('OTHER');
        $project = $task->project()->firstOrFail();

        $access = app(TimesheetAccess::class);
        $policy = app(TimeEntryPolicy::class);

        expect($access->allows($owner, Capability::Record))->toBeFalse();
        Gate::define('timesheet.record', fn ($actor) => $actor->is($owner));
        Gate::define('timesheet.reports', fn ($actor) => $actor->is($manager) || $actor->is($admin));
        Gate::define('timesheet.approve', fn ($actor) => $actor->is($manager) || $actor->is($owner));
        Gate::define('timesheet.manage', fn ($actor) => $actor->is($admin));

        $project->users()->attach([$owner->getKey(), $manager->getKey()]);
        expect($policy->create($owner, $task))->toBeFalse();
        $task->users()->attach($owner);
        expect(Gate::forUser($owner)->allows('create', [TimeEntry::class, $task]))->toBeTrue()
            ->and($policy->create($owner, $otherTask))->toBeFalse();

        $entry = (new TimeEntry)->forceFill(['user_id' => $owner->getKey(), 'task_id' => $task->getKey(), 'status' => EntryStatus::Draft]);
        $other = (new TimeEntry)->forceFill(['user_id' => $owner->getKey(), 'task_id' => $otherTask->getKey(), 'status' => EntryStatus::Draft]);

        expect($policy->view($owner, $entry))->toBeTrue()
            ->and($policy->update($owner, $entry))->toBeTrue()
            ->and($policy->view($manager, $entry))->toBeTrue()
            ->and($policy->view($manager, $other))->toBeFalse()
            ->and($policy->view($admin, $other))->toBeTrue()
            ->and($policy->update($manager, $entry))->toBeFalse()
            ->and($policy->approve($owner, $entry))->toBeFalse()
            ->and($policy->approve($manager, $entry))->toBeTrue()
            ->and($policy->approve($manager, $other))->toBeFalse();

        $entry->forceFill(['status' => EntryStatus::Approved]);
        expect($policy->update($owner, $entry))->toBeFalse()
            ->and($policy->delete($owner, $entry))->toBeFalse()
            ->and($policy->reopen($manager, $entry))->toBeFalse();

        $task->users()->detach($owner);
        expect($policy->create($owner, $task))->toBeFalse();
    } finally {
        $fixture->down();
    }
});
