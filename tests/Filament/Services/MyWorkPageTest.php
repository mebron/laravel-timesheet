<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Filament\Pages\Services\CycleWorkspacePage;
use Mebron\Timesheet\Filament\Pages\Services\MyWorkPage;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ReminderSnooze;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\Reminders\Reminder;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderDispatcher;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

final class WorkFakeStore implements DocumentStore
{
    public function types(): array
    {
        return ['pan' => 'PAN card'];
    }

    public function forClient(Client $client): array
    {
        return [];
    }

    public function store(Client $client, string $type, UploadedFile $file, ?CarbonImmutable $expiresOn, Authenticatable $actor): string
    {
        return 'doc-'.$file->getClientOriginalName();
    }
}

final class WorkFakePublisher implements DeliverablePublisher
{
    public function publish(Client $client, UploadedFile $file, string $label, bool $visibleToClient, Authenticatable $actor): string
    {
        return 'pub-'.$file->getClientOriginalName();
    }

    public function url(string $reference): ?string
    {
        return 'https://files.test/'.$reference;
    }
}

function withWorkPanel(Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-05-10 09:00:00', 'UTC')));
        app()->instance(DocumentStore::class, new WorkFakeStore);
        app()->instance(DeliverablePublisher::class, new WorkFakePublisher);
        $manager = $fixture->employee();
        $staff = $fixture->employee();
        $other = $fixture->employee();
        Gate::define('timesheet.services.manage', fn ($user) => $user->is($manager));
        Gate::define('timesheet.services.work', fn ($user) => $user->is($staff) || $user->is($other));
        Filament::setCurrentPanel('staff');
        Filament::bootCurrentPanel();
        $test($manager, $staff, $other);
    } finally {
        $fixture->down();
    }
}

function workCycle(Authenticatable $assignee, string $name, string $due, string $plan = '2026-05-20'): ServiceCycle
{
    $service = ClientService::factory()->create(['assigned_user_id' => $assignee->getAuthIdentifier(), 'name' => $name]);
    $cycle = ServiceCycle::factory()->create(['client_service_id' => $service->getKey(), 'due_date' => $due, 'original_due_date' => $due]);
    CycleStage::factory()->create(['cycle_id' => $cycle->getKey(), 'name' => 'Preparation '.$name, 'position' => 1, 'planned_date' => $plan, 'original_planned_date' => $plan]);
    CycleStage::factory()->create(['cycle_id' => $cycle->getKey(), 'name' => 'Filed '.$name, 'position' => 2, 'is_filing' => true, 'planned_date' => $due, 'original_planned_date' => $due]);

    return $cycle;
}

it('lists only the staff members own cycles sorted by due date', function (): void {
    withWorkPanel(function ($manager, $staff, $other): void {
        workCycle($staff, 'Later service', '2026-08-01');
        workCycle($staff, 'Sooner service', '2026-06-01');
        workCycle($other, 'Foreign service', '2026-05-30');

        $this->actingAs($staff);
        Livewire::test(MyWorkPage::class)
            ->assertOk()
            ->assertSeeInOrder(['Sooner service', 'Later service'])
            ->assertDontSee('Foreign service');
    });
});

it('flags delayed cycles in red and leaves healthy ones unflagged', function (): void {
    withWorkPanel(function ($manager, $staff): void {
        $this->actingAs($staff);

        workCycle($staff, 'Healthy service', '2026-08-01');
        Livewire::test(MyWorkPage::class)->assertSee('Healthy service')->assertDontSee('Delayed');

        workCycle($staff, 'Late service', '2026-05-01', '2026-04-20');
        Livewire::test(MyWorkPage::class)->assertSee('Late service')->assertSee('Delayed')->assertSeeHtml('fi-color-danger');
    });
});

it('forbids opening a cycle the staff member does not work on', function (): void {
    withWorkPanel(function ($manager, $staff, $other): void {
        $foreign = workCycle($other, 'Foreign service', '2026-06-01');

        $this->actingAs($staff);
        Livewire::test(CycleWorkspacePage::class, ['cycle' => $foreign->getKey()])->assertForbidden();

        $this->actingAs($other);
        Livewire::test(CycleWorkspacePage::class, ['cycle' => $foreign->getKey()])->assertOk()->assertSee('Foreign service');
    });
});

it('requires a delay reason when a stage is completed late and saves it once given', function (): void {
    withWorkPanel(function ($manager, $staff): void {
        $this->actingAs($staff);
        $cycle = workCycle($staff, 'Late service', '2026-06-01', '2026-05-01');
        $stage = $cycle->stages()->firstOrFail();
        $action = TestAction::make('updateStage')->arguments(['stage' => $stage->getKey()]);

        Livewire::test(CycleWorkspacePage::class, ['cycle' => $cycle->getKey()])
            ->callAction($action, data: ['status' => 'done', 'actual_date' => '2026-05-08'])
            ->assertHasActionErrors(['delay_reason' => 'required']);
        expect($stage->fresh()->status)->toBe(StageStatus::Pending);

        Livewire::test(CycleWorkspacePage::class, ['cycle' => $cycle->getKey()])
            ->callAction($action, data: [
                'status' => 'done', 'actual_date' => '2026-05-08',
                'delay_reason' => 'workload', 'delay_explanation' => 'Team was short staffed that week',
            ])
            ->assertHasNoActionErrors();
        $stage = $stage->fresh();
        expect($stage->status)->toBe(StageStatus::Done)
            ->and($stage->actual_date->toDateString())->toBe('2026-05-08')
            ->and($stage->delay_reason->value)->toBe('workload');
    });
});

it('saves an on-time stage update without any delay reason', function (): void {
    withWorkPanel(function ($manager, $staff): void {
        $this->actingAs($staff);
        $cycle = workCycle($staff, 'Healthy service', '2026-08-01');
        $stage = $cycle->stages()->firstOrFail();

        Livewire::test(CycleWorkspacePage::class, ['cycle' => $cycle->getKey()])
            ->callAction(TestAction::make('updateStage')->arguments(['stage' => $stage->getKey()]), data: ['status' => 'done', 'actual_date' => '2026-05-09'])
            ->assertHasNoActionErrors();
        expect($stage->fresh()->status)->toBe(StageStatus::Done);
    });
});

it('offers snooze for one and two days only and applies it', function (): void {
    withWorkPanel(function ($manager, $staff): void {
        $cycle = workCycle($staff, 'Snooze service', '2026-05-25');
        app(ReminderDispatcher::class)->send(
            Reminder::make(ReminderType::DueApproaching, $cycle, [$staff], Reminder::cycleParams($cycle) + ['days' => 15]),
            CarbonImmutable::parse('2026-05-10', 'UTC'),
        );
        $id = (string) $staff->notifications()->sole()->getKey();

        $this->actingAs($staff);
        Livewire::test(MyWorkPage::class)
            ->assertSee('Snooze 1 day')->assertSee('Snooze 2 days')->assertDontSee('Snooze 3 days')
            ->call('snooze', $id, 2)
            ->assertSee('Snoozed');

        $snooze = ReminderSnooze::query()->sole();
        expect($snooze->user_id)->toBe($staff->getKey())
            ->and($snooze->snoozed_until->toDateString())->toBe('2026-05-12');

        Livewire::test(MyWorkPage::class)->call('snooze', $id, 3)->assertStatus(422);
        expect(ReminderSnooze::query()->sole()->snoozed_until->toDateString())->toBe('2026-05-12');
    });
});

it('puts the workspace url on staff reminders when the panel is active', function (): void {
    withWorkPanel(function ($manager, $staff): void {
        $cycle = workCycle($staff, 'Linked service', '2026-05-25');
        app(ReminderDispatcher::class)->send(
            Reminder::make(ReminderType::DueApproaching, $cycle, [$staff], Reminder::cycleParams($cycle) + ['days' => 15]),
            CarbonImmutable::parse('2026-05-10', 'UTC'),
        );

        $notification = DatabaseNotification::query()->sole();
        expect($notification->data['url'])->toBe(CycleWorkspacePage::getUrl(['cycle' => $cycle->getKey()], panel: 'staff'))
            ->and($notification->data['url'])->toContain('/'.$cycle->getKey());
    });
});

it('adds notes, files and document requests from the workspace and closes it out', function (): void {
    withWorkPanel(function ($manager, $staff): void {
        $this->actingAs($staff);
        $cycle = workCycle($staff, 'Busy service', '2026-08-01');
        $page = fn () => Livewire::test(CycleWorkspacePage::class, ['cycle' => $cycle->getKey()]);

        $page()->callAction('addNote', data: ['body' => 'Called the client', 'filing_reference' => 'REF-1', 'share_with_client' => true])
            ->assertHasNoActionErrors();
        $note = $cycle->notes()->sole();
        expect($note->body)->toBe('Called the client')->and($note->share_with_client)->toBeTrue();

        $page()->callAction('requestDocuments', data: ['items' => [['document_type' => 'pan', 'label' => 'Director PAN']]])
            ->assertHasNoActionErrors();
        $request = DocumentRequest::query()->sole();

        $page()->callAction(TestAction::make('receiveDocument')->arguments(['request' => $request->getKey()]), data: [
            'file' => UploadedFile::fake()->create('pan.pdf', 10, 'application/pdf'), 'expires_on' => '2030-01-01',
        ])->assertHasNoActionErrors();
        expect($request->fresh()->status)->toBe(DocumentRequestStatus::Received)
            ->and($request->fresh()->host_document_reference)->toBe('doc-pan.pdf');

        $page()->callAction('requestDocuments', data: ['items' => [['document_type' => 'pan', 'label' => 'Second PAN']]]);
        $second = DocumentRequest::query()->where('label', 'Second PAN')->sole();
        $page()->callAction(TestAction::make('waiveDocument')->arguments(['request' => $second->getKey()]), data: ['reason' => 'Not needed'])
            ->assertHasNoActionErrors();
        expect($second->fresh()->status)->toBe(DocumentRequestStatus::Waived);

        $page()->callAction('uploadFile', data: [
            'kind' => 'deliverable', 'label' => 'Filed return', 'file' => UploadedFile::fake()->create('return.pdf', 10, 'application/pdf'),
        ])->assertHasNoActionErrors();
        expect($cycle->deliverables()->sole()->host_reference)->toBe('pub-return.pdf');

        $page()->callAction('requestClosure')->assertHasNoActionErrors();
        expect($cycle->fresh()->status)->toBe(CycleStatus::ClosureRequested);
    });
});

it('keeps date-setting actions for managers only', function (): void {
    withWorkPanel(function ($manager, $staff): void {
        $cycle = workCycle($staff, 'Dated service', '2026-08-01');
        $stage = $cycle->stages()->firstOrFail();
        $change = TestAction::make('changePlannedDate')->arguments(['stage' => $stage->getKey()]);

        $this->actingAs($staff);
        Livewire::test(CycleWorkspacePage::class, ['cycle' => $cycle->getKey()])
            ->assertActionHidden('addStage')
            ->assertActionHidden($change);

        $this->actingAs($manager);
        Livewire::test(CycleWorkspacePage::class, ['cycle' => $cycle->getKey()])
            ->assertActionVisible('addStage')
            ->callAction($change, data: ['date' => '2026-05-22', 'reason' => 'Client asked'])
            ->assertHasNoActionErrors();
        expect($stage->fresh()->planned_date->toDateString())->toBe('2026-05-22');
    });
});

it('gives the cycle workspace a title before it is mounted, so permission plugins can label it', function () {
    expect((new CycleWorkspacePage)->getTitle())->toBe('Workspace');
});
