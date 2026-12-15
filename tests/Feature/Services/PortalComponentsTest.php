<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\DeliverableKind;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleDeliverable;
use Mebron\Timesheet\Models\Services\CycleNote;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Portal\ActionNeeded;
use Mebron\Timesheet\Portal\MyServices;
use Mebron\Timesheet\Portal\NotificationsBell;
use Mebron\Timesheet\Portal\NotificationsList;
use Mebron\Timesheet\Tests\RecordsFixture;
use Mebron\Timesheet\TimesheetServiceProvider;

final class PortalFakePublisher implements DeliverablePublisher
{
    public function publish(Client $client, UploadedFile $file, string $label, bool $visibleToClient, Authenticatable $actor): string
    {
        return 'x';
    }

    public function url(string $reference): ?string
    {
        return 'https://files.test/'.$reference;
    }
}

function withPortalFixture(Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        app()->instance(DeliverablePublisher::class, new PortalFakePublisher);
        $staff = $fixture->employee();
        $contact = $fixture->employee();
        $stranger = $fixture->employee();
        $service = ClientService::factory()->create(['assigned_user_id' => $staff->getKey(), 'name' => 'GST filing']);
        DB::table('timesheet_client_contacts')->insert(['client_id' => $service->client_id, 'user_id' => $contact->getKey()]);
        $other = ClientService::factory()->create(['assigned_user_id' => $staff->getKey(), 'name' => 'OTHER-CLIENT-SERVICE']);
        $cycle = ServiceCycle::factory()->create(['client_service_id' => $service->getKey(), 'due_date' => '2099-08-01', 'period_label' => 'Aug 2099']);
        ServiceCycle::factory()->create(['client_service_id' => $other->getKey(), 'period_start' => '2021-01-01']);
        CycleStage::factory()->create([
            'cycle_id' => $cycle->getKey(), 'name' => 'Prepare', 'planned_date' => '2099-07-10', 'actual_date' => '2099-07-12',
            'status' => StageStatus::Delayed, 'delay_reason' => 'client_delay', 'delay_explanation' => 'SECRET-EXPLANATION',
        ]);
        CycleStage::factory()->create(['cycle_id' => $cycle->getKey(), 'name' => 'Approve', 'awaits_client' => AwaitsClient::Approval, 'planned_date' => '2099-07-25', 'status' => StageStatus::Pending]);
        foreach ([['Shared <b>note</b>', true], ['SECRET-INTERNAL', false]] as [$body, $share]) {
            (new CycleNote)->forceFill(['cycle_id' => $cycle->getKey(), 'author_id' => $staff->getKey(), 'body' => $body, 'share_with_client' => $share, 'created_at' => now()])->save();
        }
        foreach ([[DeliverableKind::Draft, 'Draft v1', 'ref-draft'], [DeliverableKind::WorkingFile, 'SECRET-WORKING', 'ref-work']] as [$kind, $label, $ref]) {
            (new CycleDeliverable)->forceFill(['cycle_id' => $cycle->getKey(), 'kind' => $kind, 'label' => $label, 'host_reference' => $ref, 'uploaded_by' => $staff->getKey(), 'created_at' => now()])->save();
        }
        DocumentRequest::query()->forceCreate(['cycle_id' => $cycle->getKey(), 'document_type' => 'pan', 'label' => 'PAN card', 'status' => 'requested', 'requested_at' => now('UTC')]);
        $test($contact, $stranger);
    } finally {
        $fixture->down();
    }
}

function portalNotify(object $user, string $module = 'timesheet_services', string $title = 'Reminder'): string
{
    $id = (string) Str::uuid();
    DatabaseNotification::query()->forceCreate([
        'id' => $id, 'type' => 'x', 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->getKey(),
        'data' => ['module' => $module, 'type' => 't', 'title' => $title, 'body' => 'Body', 'url' => null],
    ]);

    return $id;
}

it('shows a contact their services with the stage tracker and nothing internal', function (): void {
    withPortalFixture(function ($contact): void {
        $html = Livewire::actingAs($contact)->test(MyServices::class)->assertOk()
            ->assertSee('GST filing')->assertSee('Prepare')->assertSee('2099-07-10')->assertSee('2099-07-12')
            ->assertSee('Shared &lt;b&gt;note&lt;/b&gt;', false)
            ->assertSee('https://files.test/ref-draft', false)
            ->assertDontSee('OTHER-CLIENT-SERVICE')->assertDontSee('SECRET-INTERNAL')->assertDontSee('SECRET-EXPLANATION')
            ->assertDontSee('client_delay')->assertDontSee('SECRET-WORKING')->assertDontSee('ref-work')
            ->html();

        expect($html)->not->toContain('<b>note</b>');
    });
});

it('lists action needed items for the contact', function (): void {
    withPortalFixture(function ($contact, $stranger): void {
        Livewire::actingAs($contact)->test(ActionNeeded::class)->assertSee('PAN card')->assertSee('Approve draft');
        Livewire::actingAs($stranger)->test(ActionNeeded::class)->assertDontSee('PAN card');
    });
});

it('refuses guests', function (): void {
    withPortalFixture(function (): void {
        foreach ([MyServices::class, ActionNeeded::class, NotificationsBell::class, NotificationsList::class] as $component) {
            Livewire::test($component)->assertForbidden();
        }
    });
});

it('only marks the actors own module notifications read', function (): void {
    withPortalFixture(function ($contact, $stranger): void {
        $mine = portalNotify($contact);
        $foreign = portalNotify($stranger);
        $otherModule = portalNotify($contact, 'other_module');

        $bell = Livewire::actingAs($contact)->test(NotificationsBell::class)->assertSet('unreadCount', 1);
        $bell->call('markRead', $foreign)->call('markRead', $otherModule);
        expect(DatabaseNotification::query()->find($foreign)->read_at)->toBeNull()
            ->and(DatabaseNotification::query()->find($otherModule)->read_at)->toBeNull();

        $bell->call('markRead', $mine)->assertSet('unreadCount', 0);
        expect(DatabaseNotification::query()->find($mine)->read_at)->not->toBeNull();
    });
});

it('lists and paginates the module notifications and marks all read', function (): void {
    withPortalFixture(function ($contact, $stranger): void {
        foreach (range(1, 22) as $i) {
            portalNotify($contact, title: 'Note '.$i);
        }
        portalNotify($contact, 'other_module', 'ELSEWHERE');
        portalNotify($stranger, title: 'FOREIGN');

        $list = Livewire::actingAs($contact)->test(NotificationsList::class)
            ->assertSee('Note')->assertDontSee('ELSEWHERE')->assertDontSee('FOREIGN');
        expect(substr_count($list->html(), 'data-notification'))->toBe(20);

        $list->call('markAllRead');
        expect(DatabaseNotification::query()->whereNull('read_at')->count())->toBe(1 + 1);
    });
});

it('registers portal components only when enabled and Livewire exists', function (): void {
    expect(Livewire::new('timesheet-services.my-services'))->toBeInstanceOf(MyServices::class);

    config()->set('timesheet.features.client_portal', false);
    expect(new TimesheetServiceProvider(app())->registerPortalComponents())->toBeFalse();
});

it('boots without registering when the Livewire class is reported absent', function (): void {
    config()->set('timesheet.features.client_portal', true);
    TimesheetServiceProvider::$livewireAvailable = false;

    try {
        expect((new TimesheetServiceProvider(app()))->registerPortalComponents())->toBeFalse();
    } finally {
        TimesheetServiceProvider::$livewireAvailable = null;
    }

    expect((new TimesheetServiceProvider(app()))->registerPortalComponents())->toBeTrue();
});
