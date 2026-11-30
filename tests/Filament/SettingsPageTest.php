<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Mebron\Timesheet\Filament\Pages\SettingsPage;
use Mebron\Timesheet\Filament\Resources\Pages\ListClients;
use Mebron\Timesheet\Filament\Resources\Pages\ListProjects;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Services\MasterDataService;
use Mebron\Timesheet\Services\RoleSettingsService;
use Mebron\Timesheet\Tests\Fixtures\Models\FixtureRole;
use Mebron\Timesheet\Tests\RecordsFixture;

it('saves guard-scoped role filters and enforces them when assigning staff or contacts', function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        config()->set('permission.models.role', FixtureRole::class);
        Schema::create('fixture_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('fixture_role_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
        });

        $admin = $fixture->employee();
        $staff = $fixture->employee();
        $contact = $fixture->employee();
        $staffRole = (new FixtureRole)->forceFill(['name' => 'staff', 'guard_name' => 'web']);
        $staffRole->save();
        $contactRole = (new FixtureRole)->forceFill(['name' => 'customer', 'guard_name' => 'web']);
        $contactRole->save();
        (new FixtureRole)->forceFill(['name' => 'other-guard', 'guard_name' => 'api'])->save();
        $staff->roles()->attach($staffRole);
        $contact->roles()->attach($contactRole);

        $task = $fixture->task();
        $project = $task->project()->firstOrFail();
        $project->users()->attach($contact);
        $client = Client::factory()->create();

        Gate::define('timesheet.manage', fn ($user) => $user->is($admin));
        Filament::setCurrentPanel('staff');
        Filament::bootCurrentPanel();
        $this->actingAs($staff);
        Livewire::test(SettingsPage::class)->assertForbidden();
        expect(fn () => app(RoleSettingsService::class)->save($staff, 'staff', 'customer'))->toThrow(AuthorizationException::class);

        $this->actingAs($admin);
        Livewire::test(SettingsPage::class)->fillForm(['staff_role' => 'other-guard', 'client_role' => 'customer'])
            ->call('save')->assertHasErrors(['filters.staff_role']);
        Livewire::test(SettingsPage::class)->fillForm(['staff_role' => 'staff', 'client_role' => 'customer'])
            ->call('save')->assertHasNoErrors();
        Livewire::test(SettingsPage::class)->assertSet('filters.staff_role', 'staff')->assertSet('filters.client_role', 'customer');

        $projects = Livewire::test(ListProjects::class)->mountAction(TestAction::make('members')->table($project));
        $picker = $projects->instance()->getSchema('mountedActionSchema0')->getComponent('ids');
        expect($picker->getOptions())->toHaveKey($staff->getKey())->not->toHaveKey($contact->getKey())
            ->and($picker->getOptionLabels())->toHaveKey($contact->getKey());

        $service = app(MasterDataService::class);
        $service->setProjectMembers($admin, $project->getKey(), [$staff->getKey(), $contact->getKey()]);
        expect(fn () => $service->setTaskMembers($admin, $project->getKey(), $task->getKey(), [$contact->getKey()]))->toThrow(DomainException::class)
            ->and(fn () => $service->setClientContact($admin, $client->getKey(), $staff->getKey()))->toThrow(DomainException::class)
            ->and(fn () => $service->setProjectMembers($admin, $project->getKey(), [$admin->getKey()]))->toThrow(DomainException::class);

        $clients = Livewire::test(ListClients::class)->mountAction(TestAction::make('contact')->table($client));
        $picker = $clients->instance()->getSchema('mountedActionSchema0')->getComponent('user_id');
        expect($picker->getOptions())->toHaveKey($contact->getKey())->not->toHaveKey($staff->getKey());
        $clients->fillForm(['user_id' => (string) $contact->getKey()])->callMountedAction()->assertHasNoActionErrors();
        expect(DB::table('timesheet_client_contacts')->where('client_id', $client->getKey())->value('user_id'))->toBe($contact->getKey())
            ->and(AuditEvent::query()->whereIn('event', ['role_filters_updated', 'contact_updated'])->count())->toBe(2);

        $service->setClientContact($admin, $client->getKey(), null);
        expect(DB::table('timesheet_client_contacts')->where('client_id', $client->getKey())->exists())->toBeFalse();
    } finally {
        Schema::dropIfExists('fixture_role_user');
        Schema::dropIfExists('fixture_roles');
        $fixture->down();
    }
})->group('database');
