<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Mebron\Timesheet\Filament\Resources\Pages\ListClients;
use Mebron\Timesheet\Filament\Resources\Pages\ListProjects;
use Mebron\Timesheet\Filament\Resources\Pages\ListTasks;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Tests\RecordsFixture;

it('loads authorized master data and routes writes through the audited service', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $admin = $fixture->employee();
        $employee = $fixture->employee();
        Gate::define('timesheet.manage', fn ($user) => $user->is($admin));
        Filament::setCurrentPanel('staff');
        Filament::bootCurrentPanel();

        $this->actingAs($employee);
        Livewire::test(ListClients::class)->assertForbidden();

        $this->actingAs($admin);
        $component = Livewire::test(ListClients::class)
            ->callAction('create', data: ['name' => 'Example', 'code' => 'example'])
            ->assertHasNoActionErrors();

        $client = Client::query()->where('code', 'EXAMPLE')->sole();

        $component->callAction('create', data: ['name' => 'Duplicate', 'code' => 'EXAMPLE'])
            ->assertHasActionErrors(['code'])->unmountAction();

        $component->callAction(TestAction::make('edit')->table($client), data: ['name' => 'Updated', 'code' => 'EXAMPLE'])
            ->assertHasNoActionErrors()
            ->callAction(TestAction::make('archive')->table($client))->assertHasNoActionErrors();
        expect($client->fresh()->getAttribute('name'))->toBe('Updated')
            ->and($client->fresh()->getAttribute('archived_at'))->not->toBeNull();

        Livewire::test(ListClients::class)->assertActionHidden(TestAction::make('archive')->table($client))
            ->callAction(TestAction::make('unarchive')->table($client))->assertHasNoActionErrors();
        expect($client->fresh()->getAttribute('archived_at'))->toBeNull();
    } finally {
        $fixture->down();
    }
});

it('preloads host users, searches by name and scopes task choices to project members', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $admin = $fixture->employee();
        $member = $fixture->employee();
        $member->forceFill(['name' => 'Morgan Example', 'email' => 'morgan@example.test'])->save();
        $other = $fixture->employee();
        $other->forceFill(['name' => 'Alex Outside'])->save();
        $task = $fixture->task();
        $project = $task->project()->firstOrFail();

        Gate::define('timesheet.manage', fn ($user) => $user->is($admin));
        Filament::setCurrentPanel('staff');
        Filament::bootCurrentPanel();
        $this->actingAs($admin);

        $projects = Livewire::test(ListProjects::class);
        $projects->mountAction(TestAction::make('members')->table($project));
        $picker = $projects->instance()->getSchema('mountedActionSchema0')->getComponent('ids');
        expect($picker)->toBeInstanceOf(Select::class)
            ->and($picker->isPreloaded())->toBeTrue()
            ->and($picker->getOptions())->toHaveKey($member->getKey())
            ->and($picker->getSearchResults('Morgan'))->toHaveKeys([$member->getKey()])
            ->and($picker->getSearchResults('morgan@example.test'))->toHaveCount(1)
            ->and($picker->getSearchResults((string) $member->getKey()))->toHaveKey($member->getKey());

        $projects->fillForm(['ids' => [(string) $member->getKey()]])->callMountedAction()->assertHasNoActionErrors();
        expect($project->users()->firstOrFail()->is($member))->toBeTrue();

        $tasks = Livewire::test(ListTasks::class)->mountAction(TestAction::make('members')->table($task));
        $picker = $tasks->instance()->getSchema('mountedActionSchema0')->getComponent('ids');
        expect($picker->getOptions())->toHaveCount(1)
            ->and($picker->getOptions())->toHaveKey($member->getKey())
            ->and($picker->getSearchResults('Alex'))->toBe([]);
        $tasks->fillForm(['ids' => [(string) $member->getKey()]])->callMountedAction()->assertHasNoActionErrors();
        expect($task->users()->firstOrFail()->is($member))->toBeTrue();

        $tasks->callAction(TestAction::make('members')->table($task), data: ['ids' => []])->assertHasNoActionErrors();
        expect($task->users()->exists())->toBeFalse();
    } finally {
        $fixture->down();
    }
});
