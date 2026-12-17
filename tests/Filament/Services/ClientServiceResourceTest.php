<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Contracts\Services\ClientDirectory;
use Mebron\Timesheet\Data\Services\TemplateData;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DeliverableKind;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Filament\Resources\Services\ClientServiceResource;
use Mebron\Timesheet\Filament\Resources\Services\Pages\CreateClientService;
use Mebron\Timesheet\Filament\Resources\Services\Pages\ListClientServices;
use Mebron\Timesheet\Filament\Resources\Services\Pages\ViewClientService;
use Mebron\Timesheet\Filament\TimesheetPlugin;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleDeliverable;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Services\ClientServices\TemplateService;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

final class ResourceFakeDirectory implements ClientDirectory
{
    public function search(string $term, int $limit = 50): array
    {
        return ['ACME-1' => 'Acme Host Trading'];
    }

    public function resolve(string|int $hostKey, Authenticatable $actor): Client
    {
        return Client::query()->firstOrCreate(['host_key' => (string) $hostKey], ['name' => 'Acme Host Trading', 'code' => 'HOST-'.$hostKey]);
    }

    public function all(): iterable
    {
        return ['ACME-1'];
    }
}

/** A host whose client keys are numeric ids, which the client select casts to integers. */
final class NumericKeyFakeDirectory implements ClientDirectory
{
    public function search(string $term, int $limit = 50): array
    {
        return ['42' => 'Numeric Host Co'];
    }

    public function resolve(string|int $hostKey, Authenticatable $actor): Client
    {
        return Client::query()->where('host_key', (string) $hostKey)->first()
            ?? Client::factory()->create(['host_key' => (string) $hostKey, 'name' => 'Numeric Host Co']);
    }

    public function all(): iterable
    {
        return ['42'];
    }
}

function withServicePanel(Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-05-10 09:00:00', 'UTC')));
        $manager = $fixture->employee();
        $staff = $fixture->employee();
        Gate::define('timesheet.services.manage', fn ($user) => $user->is($manager));
        Gate::define('timesheet.services.work', fn ($user) => $user->is($staff));
        Filament::setCurrentPanel('staff');
        Filament::bootCurrentPanel();
        $test($manager, $staff);
    } finally {
        $fixture->down();
    }
}

function resourceTemplate(Authenticatable $manager): ServiceTemplate
{
    return app(TemplateService::class)->save($manager, null, TemplateData::fromArray([
        'name' => 'VAT return',
        'code' => 'VAT',
        'frequency' => 'quarterly',
        'due_rule' => ['anchor' => 'period_end', 'offset' => 28, 'unit' => 'days'],
        'fields' => [['key' => 'trn', 'label' => 'TRN', 'type' => 'text', 'required' => true]],
        'stages' => [
            ['name' => 'Preparation', 'offset_days' => -10],
            ['name' => 'Filed', 'offset_days' => -2, 'is_filing' => true],
        ],
        'documents' => [],
    ]));
}

function serviceWithCycle(Authenticatable $staff, CycleStatus $status = CycleStatus::Open): ServiceCycle
{
    $service = ClientService::factory()->create(['assigned_user_id' => $staff->getAuthIdentifier()]);
    $cycle = ServiceCycle::factory()->create(['client_service_id' => $service->getKey(), 'status' => $status]);
    CycleStage::factory()->create(['cycle_id' => $cycle->getKey(), 'name' => 'Filed', 'is_filing' => true, 'actual_date' => '2026-10-20']);

    return $cycle;
}

it('creates a service through the wizard from previewed stages and links a project', function (): void {
    withServicePanel(function ($manager, $staff): void {
        $this->actingAs($manager);
        $template = resourceTemplate($manager);
        $client = Client::factory()->create(['name' => 'Acme Trading']);

        $component = Livewire::test(CreateClientService::class)
            ->fillForm(['client' => (string) $client->getKey()])
            ->goToWizardStep(2)->assertHasNoFormErrors()
            ->fillForm([
                'template_id' => (string) $template->getKey(),
                'name' => 'VAT return',
                'start_date' => '2026-04-01',
                'frequency' => 'quarterly',
                'field_values' => ['trn' => '100200300'],
            ])
            ->goToWizardStep(3)->assertHasNoFormErrors()
            ->fillForm(['assigned_user_id' => $staff->getKey()])
            ->goToWizardStep(4)->assertHasNoFormErrors()
            ->assertFormSet(function (array $state): void {
                $stages = array_values($state['stages']);
                expect(array_column($stages, 'name'))->toBe(['Preparation', 'Filed'])
                    ->and(array_column($stages, 'planned_date'))->toBe(['2026-07-18', '2026-07-26'])
                    ->and($state['preview_due_date'])->toBe('2026-07-28');
            });

        $firstKey = array_key_first($component->get('data.stages'));
        $component->set("data.stages.$firstKey.planned_date", '2026-07-15')
            ->call('create')->assertHasNoFormErrors();

        $service = ClientService::query()->sole();
        $project = Project::query()->findOrFail($service->project_id);
        $cycle = $service->cycles()->sole();
        expect($service->client_id)->toBe($client->getKey())
            ->and($service->template_id)->toBe($template->getKey())
            ->and($service->field_values)->toBe(['trn' => '100200300'])
            ->and($project->client_id)->toBe($client->getKey())
            ->and($project->code)->toBe('SVC-'.$service->getKey())
            ->and($cycle->due_date->toDateString())->toBe('2026-07-28')
            ->and($cycle->stages()->orderBy('position')->pluck('planned_date')->map->toDateString()->all())
            ->toBe(['2026-07-15', '2026-07-26']);
    });
});

it('prefills the client from the host_client query parameter', function (): void {
    withServicePanel(function ($manager): void {
        app()->instance(ClientDirectory::class, new ResourceFakeDirectory);
        $this->actingAs($manager);

        Livewire::withQueryParams(['host_client' => 'ACME-1'])
            ->test(CreateClientService::class)
            ->assertFormSet(['client' => 'ACME-1']);
    });
});

it('forbids staff from opening the onboarding wizard', function (): void {
    withServicePanel(function ($manager, $staff): void {
        $this->actingAs($staff);

        Livewire::test(CreateClientService::class)->assertForbidden();
        expect(ClientServiceResource::canCreate())->toBeFalse();
    });
});

it('shows an error notification when closure approval is blocked', function (): void {
    withServicePanel(function ($manager, $staff): void {
        $this->actingAs($manager);
        $cycle = serviceWithCycle($staff, CycleStatus::ClosureRequested);

        Livewire::test(ViewClientService::class, ['record' => $cycle->client_service_id])
            ->assertActionVisible('approveClosure')
            ->callAction('approveClosure')
            ->assertNotified((string) __('timesheet::services.errors.closure_requirements'));

        expect($cycle->fresh()->status)->toBe(CycleStatus::ClosureRequested);
    });
});

it('requires a reason to discontinue a service', function (): void {
    withServicePanel(function ($manager, $staff): void {
        $this->actingAs($manager);
        $cycle = serviceWithCycle($staff);
        $service = ClientService::query()->findOrFail($cycle->client_service_id);

        Livewire::test(ViewClientService::class, ['record' => $service->getKey()])
            ->callAction('discontinue', data: ['reason' => ''])
            ->assertHasActionErrors(['reason' => 'required']);
        Livewire::test(ViewClientService::class, ['record' => $service->getKey()])
            ->callAction('discontinue', data: ['reason' => 'no'])
            ->assertHasActionErrors(['reason']);
        expect($service->fresh()->status)->toBe(ServiceStatus::Active);

        Livewire::test(ViewClientService::class, ['record' => $service->getKey()])
            ->callAction('discontinue', data: ['reason' => 'Client left'])
            ->assertHasNoActionErrors();
        expect($service->fresh()->status)->toBe(ServiceStatus::Discontinued)
            ->and($service->fresh()->discontinued_reason)->toBe('Client left');
    });
});

it('hides the change log and admin actions from staff who only work on the service', function (): void {
    withServicePanel(function ($manager, $staff): void {
        $cycle = serviceWithCycle($staff);

        $this->actingAs($staff);
        Livewire::test(ViewClientService::class, ['record' => $cycle->client_service_id])
            ->assertOk()
            ->assertSee('Synthetic client service')
            ->assertDontSee((string) __('timesheet::services.client_services.change_log'))
            ->assertActionHidden('discontinue')
            ->assertActionHidden('reassign')
            ->assertActionHidden('changeDueDate')
            ->assertActionHidden('addStage');

        $this->actingAs($manager);
        Livewire::test(ViewClientService::class, ['record' => $cycle->client_service_id])
            ->assertOk()
            ->assertSee((string) __('timesheet::services.client_services.change_log'))
            ->assertActionVisible('discontinue')
            ->assertActionVisible('addStage')
            ->callAction('changeDueDate', data: ['date' => '2026-11-04', 'reason' => 'Extension granted'])
            ->assertHasNoActionErrors();
        expect($cycle->fresh()->due_date->toDateString())->toBe('2026-11-04');
    });
});

it('lists services for managers with filters and deletes a service without activity', function (): void {
    withServicePanel(function ($manager, $staff): void {
        $this->actingAs($manager);
        $active = ClientService::factory()->create(['name' => 'Active one', 'assigned_user_id' => $staff->getKey()]);
        $stopped = ClientService::factory()->create(['name' => 'Stopped one', 'assigned_user_id' => $staff->getKey(), 'status' => ServiceStatus::Discontinued]);

        Livewire::test(ListClientServices::class)->assertOk()
            ->assertCanSeeTableRecords([$active, $stopped])
            ->filterTable('status', 'discontinued')
            ->assertCanSeeTableRecords([$stopped])->assertCanNotSeeTableRecords([$active]);

        $busy = serviceWithCycle($staff);
        Livewire::test(ViewClientService::class, ['record' => $busy->client_service_id])
            ->assertActionHidden('delete');

        Livewire::test(ViewClientService::class, ['record' => $active->getKey()])
            ->assertActionVisible('delete')
            ->callAction('delete')
            ->assertRedirect(ClientServiceResource::getUrl('index'));
        expect(ClientService::query()->find($active->getKey()))->toBeNull();
    });
});

it('limits staff to their own services in the list, filters and by URL', function (): void {
    withServicePanel(function ($manager, $staff): void {
        $own = ClientService::factory()->create(['name' => 'Own service', 'assigned_user_id' => $staff->getKey()]);
        $other = ClientService::factory()->create(['name' => 'Other service', 'assigned_user_id' => $manager->getKey()]);

        $this->actingAs($staff);
        Livewire::test(ListClientServices::class)->assertOk()
            ->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$other])
            ->assertTableFilterHidden('assigned_user_id');
        expect(array_keys(ClientServiceResource::clientFilterOptions()))->toBe([$own->client_id]);

        Livewire::test(ViewClientService::class, ['record' => $other->getKey()])->assertNotFound();

        $this->actingAs($manager);
        expect(ClientServiceResource::clientFilterOptions())->toHaveKeys([$own->client_id, $other->client_id]);
    });
});

it('keeps typed planned dates on rows without offsets when recalculating', function (): void {
    withServicePanel(function ($manager, $staff): void {
        $this->actingAs($manager);
        $client = Client::factory()->create();

        $component = Livewire::test(CreateClientService::class)
            ->fillForm([
                'client' => (string) $client->getKey(), 'template_id' => 'custom', 'name' => 'Audit support',
                'start_date' => '2026-04-01', 'frequency' => 'quarterly', 'due_date' => '2026-07-28',
                'assigned_user_id' => $staff->getKey(),
            ])
            ->goToWizardStep(4)->assertHasNoFormErrors()
            ->fillForm(['stages' => [
                'a' => ['name' => 'Fieldwork', 'planned_date' => '2026-07-10', 'is_filing' => false, 'awaits_client' => null, 'offset_days' => null],
                'b' => ['name' => 'Report', 'planned_date' => '2026-07-20', 'is_filing' => true, 'awaits_client' => null, 'offset_days' => -3],
            ]])
            ->callAction(TestAction::make('recalculate')->schemaComponent());

        $stages = array_values($component->get('data.stages'));
        expect(array_column($stages, 'planned_date'))->toBe(['2026-07-10', '2026-07-25']);
    });
});

it('registers the client services resource only when the services feature is on', function (): void {
    withServicePanel(function (): void {
        expect(Filament::getCurrentPanel()->getResources())->toContain(ClientServiceResource::class);
    });

    config()->set('timesheet.features.services', false);
    $panel = Filament::getPanel('staff');
    $off = Panel::make()->id('other')->authGuard($panel->getAuthGuard());
    (new TimesheetPlugin)->register($off);
    expect($off->getResources())->not->toContain(ClientServiceResource::class);
});

it('lets managers act on an older cycle awaiting closure while a newer cycle is open', function (): void {
    withServicePanel(function ($manager, $staff): void {
        $this->actingAs($manager);
        $older = serviceWithCycle($staff, CycleStatus::ClosureRequested);
        $older->forceFill(['period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'period_label' => 'Q1 2026', 'due_date' => '2026-04-28', 'original_due_date' => '2026-04-28'])->save();
        (new CycleDeliverable)->forceFill([
            'cycle_id' => $older->getKey(), 'kind' => DeliverableKind::Deliverable, 'label' => 'Return', 'host_reference' => '1',
            'uploaded_by' => $staff->getKey(), 'created_at' => '2026-04-20 09:00:00',
        ])->save();
        $newer = ServiceCycle::factory()->create([
            'client_service_id' => $older->client_service_id, 'status' => CycleStatus::Open,
            'period_start' => '2026-04-01', 'period_end' => '2026-06-30', 'period_label' => 'Q2 2026',
            'due_date' => '2026-07-28', 'original_due_date' => '2026-07-28',
        ]);
        CycleStage::factory()->create(['cycle_id' => $newer->getKey(), 'name' => 'Filed', 'is_filing' => true]);

        Livewire::test(ViewClientService::class, ['record' => $older->client_service_id])
            ->assertActionVisible('approveClosure')
            ->assertActionVisible('rejectClosure')
            ->callAction('approveClosure', data: ['cycle_id' => (string) $older->getKey()])
            ->assertHasNoActionErrors();

        expect($older->fresh()->status)->toBe(CycleStatus::Closed)
            ->and($newer->fresh()->status)->toBe(CycleStatus::Open);
    });
});

it('changes the due date of the chosen open cycle and refuses cycles of other services', function (): void {
    withServicePanel(function ($manager, $staff): void {
        $this->actingAs($manager);
        $older = serviceWithCycle($staff);
        $older->forceFill(['period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'period_label' => 'Q1 2026', 'due_date' => '2026-04-28', 'original_due_date' => '2026-04-28'])->save();
        $newer = ServiceCycle::factory()->create([
            'client_service_id' => $older->client_service_id, 'status' => CycleStatus::Open,
            'period_start' => '2026-04-01', 'period_end' => '2026-06-30', 'period_label' => 'Q2 2026',
            'due_date' => '2026-07-28', 'original_due_date' => '2026-07-28',
        ]);
        CycleStage::factory()->create(['cycle_id' => $newer->getKey(), 'name' => 'Filed', 'is_filing' => true]);
        $foreign = serviceWithCycle($staff);

        Livewire::test(ViewClientService::class, ['record' => $older->client_service_id])
            ->callAction('changeDueDate', data: ['cycle_id' => (string) $older->getKey(), 'date' => '2026-05-05', 'reason' => 'Extension granted'])
            ->assertHasNoActionErrors();
        Livewire::test(ViewClientService::class, ['record' => $older->client_service_id])
            ->callAction('changeDueDate', data: ['cycle_id' => (string) $foreign->getKey(), 'date' => '2026-12-01', 'reason' => 'Extension granted'])
            ->assertHasActionErrors(['cycle_id']);

        expect($older->fresh()->due_date->toDateString())->toBe('2026-05-05')
            ->and($newer->fresh()->due_date->toDateString())->toBe('2026-07-28')
            ->and($foreign->fresh()->due_date->toDateString())->toBe('2026-10-28');
    });
});

it('creates a service for a host client whose key is numeric', function (): void {
    withServicePanel(function ($manager, $staff): void {
        app()->instance(ClientDirectory::class, new NumericKeyFakeDirectory);
        $this->actingAs($manager);

        Livewire::test(CreateClientService::class)
            ->fillForm([
                'client' => '42', 'template_id' => 'custom', 'name' => 'Bookkeeping',
                'start_date' => '2026-04-01', 'frequency' => 'monthly', 'due_date' => '2026-05-15',
                'assigned_user_id' => $staff->getKey(),
            ])
            ->goToWizardStep(4)->assertHasNoFormErrors()
            ->fillForm(['stages' => ['a' => ['name' => 'Filing', 'planned_date' => null, 'is_filing' => true, 'awaits_client' => 'information', 'offset_days' => null]]])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(ClientService::query()->sole()->client->host_key)->toBe('42');
    });
});

it('tells the user why saving failed when the error belongs to an earlier step', function (): void {
    withServicePanel(function ($manager, $staff): void {
        $this->actingAs($manager);
        $client = Client::factory()->create();

        Livewire::test(CreateClientService::class)
            ->fillForm([
                'client' => (string) $client->getKey(), 'template_id' => 'custom', 'name' => 'Bookkeeping',
                'start_date' => '2026-04-01', 'frequency' => 'monthly', 'due_date' => '2026-05-15',
                'assigned_user_id' => $staff->getKey(),
            ])
            ->goToWizardStep(4)->assertHasNoFormErrors()
            ->fillForm(['stages' => ['a' => ['name' => 'Filing', 'is_filing' => true, 'offset_days' => null]]])
            ->set('data.assigned_user_id', 999999)
            ->call('create')
            ->assertHasFormErrors(['assigned_user_id'])
            ->assertNotified(__('timesheet::services.client_services.fix_errors'));

        expect(ClientService::query()->count())->toBe(0);
    });
});
