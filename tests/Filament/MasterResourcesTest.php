<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Mebron\Timesheet\Filament\Resources\Pages\ListClients;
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

        $component->callAction(TestAction::make('edit')->table($client), data: ['name' => 'Updated', 'code' => 'EXAMPLE'])
            ->assertHasNoActionErrors()
            ->callAction(TestAction::make('archive')->table($client))->assertHasNoActionErrors();
        expect($client->fresh()->getAttribute('name'))->toBe('Updated')
            ->and($client->fresh()->getAttribute('archived_at'))->not->toBeNull();
    } finally {
        $fixture->down();
    }
});
