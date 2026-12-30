<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Mebron\Timesheet\Filament\Resources\Services\Pages\CreateServiceTemplate;
use Mebron\Timesheet\Filament\Resources\Services\Pages\EditServiceTemplate;
use Mebron\Timesheet\Filament\Resources\Services\Pages\ListServiceTemplates;
use Mebron\Timesheet\Filament\Resources\Services\ServiceTemplateResource;
use Mebron\Timesheet\Filament\TimesheetPlugin;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Tests\RecordsFixture;

function withTemplatePanel(Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        config()->set('timesheet.services.document_types', ['trade_licence' => 'Trade licence']);
        $manager = $fixture->employee();
        $staff = $fixture->employee();
        Gate::define('timesheet.services.manage', fn ($user) => $user->is($manager));
        Filament::setCurrentPanel('staff');
        Filament::bootCurrentPanel();
        $test($manager, $staff);
    } finally {
        $fixture->down();
    }
}

/** @return array<string, mixed> */
function templateForm(array $override = []): array
{
    return $override + [
        'name' => 'VAT return',
        'code' => 'VAT',
        'frequency' => 'quarterly',
        'description' => 'Quarterly VAT',
        'due_rule' => ['anchor' => 'period_end', 'offset' => 28, 'unit' => 'days'],
        'fields' => [['key' => 'trn', 'label' => 'TRN', 'type' => 'text', 'required' => true]],
        'stages' => [
            ['name' => 'Preparation', 'offset_days' => null, 'is_filing' => false, 'awaits_client' => null],
            ['name' => 'Filed', 'offset_days' => -2, 'is_filing' => true, 'awaits_client' => null],
        ],
        'documents' => [['document_type' => 'trade_licence', 'label' => 'Trade licence', 'required' => true]],
        'reminders' => [['key' => 'due_approaching', 'value' => '10, 3']],
    ];
}

it('lets a manager list templates and forbids staff', function (): void {
    withTemplatePanel(function ($manager, $staff): void {
        $visible = ServiceTemplate::factory()->create(['name' => 'Visible']);
        $custom = ServiceTemplate::factory()->create(['name' => 'Bespoke', 'is_custom' => true]);

        $this->actingAs($staff);
        Livewire::test(ListServiceTemplates::class)->assertForbidden();
        expect(ServiceTemplateResource::canViewAny())->toBeFalse();

        $this->actingAs($manager);
        Livewire::test(ListServiceTemplates::class)->assertOk()
            ->assertCanSeeTableRecords([$visible])->assertCanNotSeeTableRecords([$custom]);
    });
});

it('creates a template through the service with its stages', function (): void {
    withTemplatePanel(function ($manager): void {
        $this->actingAs($manager);

        Livewire::test(CreateServiceTemplate::class)
            ->fillForm(templateForm())->call('create')->assertHasNoFormErrors();

        $template = ServiceTemplate::query()->where('code', 'VAT')->sole();
        expect($template->stages->pluck('name')->all())->toBe(['Preparation', 'Filed'])
            ->and($template->stages->pluck('is_filing')->all())->toBe([false, true])
            ->and($template->stages[1]->offset_days)->toBe(-2)
            ->and($template->fields)->toHaveCount(1)
            ->and($template->documents)->toHaveCount(1)
            ->and($template->due_rule)->toBe(['anchor' => 'period_end', 'offset' => 28, 'unit' => 'days'])
            ->and($template->reminder_settings)->toBe(['due_approaching' => [10, 3]]);
    });
});

it('saves without a due rule', function (): void {
    withTemplatePanel(function ($manager): void {
        $this->actingAs($manager);

        Livewire::test(CreateServiceTemplate::class)
            ->fillForm(templateForm(['due_rule' => ['anchor' => null, 'offset' => null, 'unit' => null], 'reminders' => []]))
            ->call('create')->assertHasNoFormErrors();

        expect(ServiceTemplate::query()->where('code', 'VAT')->sole()->due_rule)->toBeNull();
    });
});

it('surfaces service validation errors on the form', function (): void {
    withTemplatePanel(function ($manager): void {
        $this->actingAs($manager);
        $twoFiling = [
            ['name' => 'A', 'offset_days' => null, 'is_filing' => true, 'awaits_client' => null],
            ['name' => 'B', 'offset_days' => null, 'is_filing' => true, 'awaits_client' => null],
        ];

        Livewire::test(CreateServiceTemplate::class)
            ->fillForm(templateForm(['stages' => $twoFiling]))->call('create')
            ->assertHasFormErrors(['stages']);

        $component = Livewire::test(CreateServiceTemplate::class)
            ->fillForm(templateForm(['fields' => [['key' => 'kind', 'label' => 'Kind', 'type' => 'select', 'options' => [], 'required' => false]]]))
            ->call('create');
        expect(array_keys($component->errors()->getMessages())[0])->toMatch('/\Adata\.fields\.[0-9a-f-]+\.options\z/');

        Livewire::test(CreateServiceTemplate::class)
            ->fillForm(templateForm(['reminders' => [['key' => 'due_approaching', 'value' => 'soon']]]))
            ->call('create')->assertHasFormErrors(['reminders']);

        expect(ServiceTemplate::query()->count())->toBe(0);
    });
});

it('edits an existing template and archives it', function (): void {
    withTemplatePanel(function ($manager): void {
        $this->actingAs($manager);
        Livewire::test(CreateServiceTemplate::class)->fillForm(templateForm())->call('create');
        $template = ServiceTemplate::query()->where('code', 'VAT')->sole();

        Livewire::test(EditServiceTemplate::class, ['record' => $template->getKey()])
            ->assertFormSet(['name' => 'VAT return', 'due_rule.offset' => 28])
            ->assertFormSet(function (array $state): void {
                expect(array_values($state['reminders']))->toBe([['key' => 'due_approaching', 'value' => '10,3']]);
            })
            ->fillForm(['name' => 'VAT returns'])->call('save')->assertHasNoFormErrors();
        expect($template->fresh()->name)->toBe('VAT returns')
            ->and($template->fresh()->stages)->toHaveCount(2);

        Livewire::test(ListServiceTemplates::class)
            ->callAction(TestAction::make('archive')->table($template))->assertHasNoActionErrors();
        expect($template->fresh()->archived_at)->not->toBeNull();
        Livewire::test(ListServiceTemplates::class)
            ->callAction(TestAction::make('unarchive')->table($template))->assertHasNoActionErrors();
        expect($template->fresh()->archived_at)->toBeNull();
    });
});

it('registers the resource only when the services feature is on', function (): void {
    withTemplatePanel(function (): void {
        expect(Filament::getCurrentPanel()->getResources())->toContain(ServiceTemplateResource::class);
    });

    config()->set('timesheet.features.services', false);
    $panel = Filament::getPanel('staff');
    $plugin = new TimesheetPlugin;
    $off = Panel::make()->id('other')->authGuard($panel->getAuthGuard());
    $plugin->register($off);
    expect($off->getResources())->not->toContain(ServiceTemplateResource::class);
});
