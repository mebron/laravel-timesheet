<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Uri;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Data\Services\ClientDocumentData;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\DeliverableKind;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Events\Services\ClosureRequested;
use Mebron\Timesheet\Events\Services\ServiceAssigned;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleDeliverable;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\ReminderLog;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Notifications\Services\ServiceReminder;
use Mebron\Timesheet\Services\ClientServices\CycleContentService;
use Mebron\Timesheet\Services\ClientServices\Defaults\LocalDeliverablePublisher;
use Mebron\Timesheet\Services\ClientServices\Reminders\ReminderType;
use Mebron\Timesheet\Services\ClientServices\Reminders\SnoozeService;
use Mebron\Timesheet\Tests\Fixtures\Models\HostEmployee;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

final class ReminderFakeStore implements DocumentStore
{
    /** @var list<ClientDocumentData> */
    public array $documents = [];

    public function types(): array
    {
        return ['pan' => 'PAN card', 'gst' => 'GST certificate'];
    }

    public function forClient(Client $client): array
    {
        return $this->documents;
    }

    public function store(Client $client, string $type, UploadedFile $file, ?CarbonImmutable $expiresOn, Authenticatable $actor): string
    {
        return 'doc-1';
    }
}

final class ReminderFakePublisher implements DeliverablePublisher
{
    private int $count = 0;

    public function publish(Client $client, UploadedFile $file, string $label, bool $visibleToClient, Authenticatable $actor): string
    {
        return 'pub-'.(++$this->count);
    }

    public function url(string $reference): ?string
    {
        return 'https://files.test/'.$reference;
    }
}

final class ReminderContext
{
    public function __construct(
        public RecordsFixture $fixture,
        public TestClock $clock,
        public ReminderFakeStore $store,
        public HostEmployee $admin,
        public HostEmployee $staff,
        public HostEmployee $contact,
        public Client $client,
        public ClientService $service,
        public ServiceCycle $cycle,
    ) {}

    public function at(string $date): void
    {
        $this->clock->instant = CarbonImmutable::parse($date.' 09:00:00', 'UTC');
    }
}

function withReminderFixture(string $date, Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $clock = new TestClock(CarbonImmutable::parse($date.' 09:00:00', 'UTC'));
        app()->instance(Clock::class, $clock);
        $store = new ReminderFakeStore;
        app()->instance(DocumentStore::class, $store);
        app()->instance(DeliverablePublisher::class, new ReminderFakePublisher);
        config()->set('mail.default', 'array');

        $person = function (string $name) use ($fixture): HostEmployee {
            $employee = $fixture->employee();
            $employee->forceFill(['name' => $name, 'email' => strtolower($name).'@example.test'])->save();

            return $employee;
        };
        $admin = $person('Admin');
        $staff = $person('Staff');
        $contact = $person('Contact');

        Gate::define('timesheet.services.manage', fn ($actor) => $actor->is($admin));
        Gate::define('timesheet.services.work', fn ($actor) => $actor->is($staff));

        $client = Client::factory()->create();
        DB::table('timesheet_client_contacts')->insert(['client_id' => $client->getKey(), 'user_id' => $contact->getKey()]);
        $service = ClientService::factory()->create(['client_id' => $client->getKey(), 'assigned_user_id' => $staff->getKey()]);
        $cycle = ServiceCycle::factory()->create([
            'client_service_id' => $service->getKey(),
            'due_date' => '2026-07-28', 'original_due_date' => '2026-07-28',
        ]);

        $test(new ReminderContext($fixture, $clock, $store, $admin, $staff, $contact, $client, $service, $cycle));
    } finally {
        $fixture->down();
    }
}

/** @return list<string> reminder types faked as sent to the notifiable */
function remindedTypes(HostEmployee $user): array
{
    return Notification::sent($user, ServiceReminder::class)
        ->map(fn (ServiceReminder $n): string => $n->toArray($user)['type'])
        ->values()->all();
}

function runReminders(): void
{
    test()->artisan('timesheet:services:remind')->assertExitCode(0);
}

it('sends due approaching on the configured days only', function (): void {
    withReminderFixture('2026-07-13', function (ReminderContext $ctx): void {
        Notification::fake();
        runReminders();
        expect(remindedTypes($ctx->staff))->toBe(['due_approaching'])
            ->and(remindedTypes($ctx->admin))->toBe([]);

        Notification::fake();
        $ctx->at('2026-07-14');
        runReminders();
        expect(remindedTypes($ctx->staff))->toBe([]);
    });
});

it('sends due missed to staff and admins the day after due and daily after', function (): void {
    withReminderFixture('2026-07-29', function (ReminderContext $ctx): void {
        Notification::fake();
        runReminders();
        expect(remindedTypes($ctx->staff))->toBe(['due_missed'])
            ->and(remindedTypes($ctx->admin))->toBe(['due_missed']);

        Notification::fake();
        $ctx->at('2026-07-30');
        runReminders();
        expect(remindedTypes($ctx->staff))->toBe(['due_missed'])
            ->and(remindedTypes($ctx->admin))->toBe(['due_missed']);
    });
});

it('does not send due missed twice when the assignee is also an admin', function (): void {
    withReminderFixture('2026-07-29', function (ReminderContext $ctx): void {
        Gate::define('timesheet.services.manage', fn ($actor) => $actor->is($ctx->admin) || $actor->is($ctx->staff));
        Notification::fake();
        runReminders();
        expect(remindedTypes($ctx->staff))->toBe(['due_missed']);
    });
});

it('sends exactly one notification when the command runs twice on the same day', function (): void {
    withReminderFixture('2026-07-13', function (ReminderContext $ctx): void {
        Notification::fake();
        test()->artisan('timesheet:services:remind')->expectsOutputToContain('Sent 2 reminder(s)')->assertExitCode(0);
        test()->artisan('timesheet:services:remind')->expectsOutputToContain('Sent 0 reminder(s)')->assertExitCode(0);

        expect(remindedTypes($ctx->staff))->toBe(['due_approaching'])
            ->and(remindedTypes($ctx->contact))->toBe(['client_deadline_upcoming'])
            ->and(ReminderLog::query()->count())->toBe(2);
    });
});

it('stores database notifications with the module marker and subject', function (): void {
    withReminderFixture('2026-07-13', function (ReminderContext $ctx): void {
        runReminders();

        $notification = $ctx->staff->notifications()->sole();
        expect($notification->data)->toMatchArray([
            'module' => 'timesheet_services',
            'type' => 'due_approaching',
            'subject_type' => 'ServiceCycle',
            'subject_id' => $ctx->cycle->getKey(),
        ])->and($notification->data['title'])->toBeString()->not->toBe('')
            ->and($notification->data['url'])->toBeNull();
    });
});

it('limits snoozing to snoozable types and the maximum window', function (): void {
    withReminderFixture('2026-07-13', function (ReminderContext $ctx): void {
        config()->set('timesheet.services.reminders.due_approaching', [15, 14]);
        runReminders();
        $id = (string) $ctx->staff->notifications()->sole()->getKey();
        $snooze = app(SnoozeService::class);
        $now = CarbonImmutable::parse('2026-07-13 09:00:00', 'UTC');

        expect(fn () => $snooze->snooze($ctx->staff, $id, $now->addDays(3)))->toThrow(ValidationException::class)
            ->and(fn () => $snooze->snooze($ctx->staff, $id, $now->subMinute()))->toThrow(ValidationException::class)
            ->and(fn () => $snooze->snooze($ctx->admin, $id, $now->addDay()))->toThrow(ValidationException::class);

        $snooze->snooze($ctx->staff, $id, $now->addDays(2));

        $ctx->at('2026-07-14');
        runReminders();
        expect($ctx->staff->notifications()->count())->toBe(1);
    });
});

it('rejects snoozing a due missed reminder', function (): void {
    withReminderFixture('2026-07-29', function (ReminderContext $ctx): void {
        runReminders();
        $id = (string) $ctx->staff->notifications()->sole()->getKey();

        expect(fn () => app(SnoozeService::class)->snooze($ctx->staff, $id, CarbonImmutable::parse('2026-07-30 09:00:00', 'UTC')))
            ->toThrow(ValidationException::class);
    });
});

it('sends due approaching to the new assignee only after reassignment', function (): void {
    withReminderFixture('2026-07-13', function (ReminderContext $ctx): void {
        $newcomer = $ctx->fixture->employee();
        $ctx->service->forceFill(['assigned_user_id' => $newcomer->getKey()])->save();

        Notification::fake();
        runReminders();
        expect(remindedTypes($newcomer))->toBe(['due_approaching'])
            ->and(remindedTypes($ctx->staff))->toBe([]);
    });
});

it('tells the client contact about requested documents immediately and every third day', function (): void {
    withReminderFixture('2026-07-15', function (ReminderContext $ctx): void {
        Notification::fake();
        app(CycleContentService::class)->requestDocuments($ctx->staff, (int) $ctx->cycle->getKey(), [
            ['document_type' => 'pan', 'label' => 'PAN card 2026'],
        ]);
        expect(remindedTypes($ctx->contact))->toBe(['client_documents_requested']);

        Notification::fake();
        $ctx->at('2026-07-17');
        runReminders();
        expect(remindedTypes($ctx->contact))->toBe([]);

        Notification::fake();
        $ctx->at('2026-07-18');
        runReminders();
        expect(remindedTypes($ctx->contact))->toBe(['client_documents_requested'])
            ->and(remindedTypes($ctx->staff))->toBe(['client_info_pending']);
    });
});

it('asks the client to approve a published draft', function (): void {
    withReminderFixture('2026-07-15', function (ReminderContext $ctx): void {
        CycleStage::factory()->create([
            'cycle_id' => $ctx->cycle->getKey(), 'name' => 'Client approval', 'position' => 1,
            'awaits_client' => AwaitsClient::Approval, 'status' => StageStatus::InProgress,
        ]);

        Notification::fake();
        app(CycleContentService::class)->uploadFile($ctx->staff, (int) $ctx->cycle->getKey(), DeliverableKind::Draft, 'Draft return', UploadedFile::fake()->create('draft.pdf'));
        expect(remindedTypes($ctx->contact))->toBe(['client_approval_pending']);

        Notification::fake();
        $ctx->at('2026-07-16');
        runReminders();
        expect(remindedTypes($ctx->contact))->toBe([]);

        Notification::fake();
        $ctx->at('2026-07-17');
        runReminders();
        expect(remindedTypes($ctx->contact))->toBe(['client_approval_pending']);
    });
});

it('tells the client a deliverable was filed with its link', function (): void {
    withReminderFixture('2026-07-15', function (ReminderContext $ctx): void {
        Notification::fake();
        app(CycleContentService::class)->uploadFile($ctx->staff, (int) $ctx->cycle->getKey(), DeliverableKind::Deliverable, 'Filed return', UploadedFile::fake()->create('filed.pdf'));

        $sent = Notification::sent($ctx->contact, ServiceReminder::class)->sole()->toArray($ctx->contact);
        $deliverable = CycleDeliverable::query()->sole();
        expect($sent['type'])->toBe('client_filed')
            ->and($sent['url'])->toBe('https://files.test/'.$deliverable->getAttribute('host_reference'))
            ->and($sent['subject_type'])->toBe('CycleDeliverable');
    });
});

it('notifies the assignee of an assignment and admins of a closure request', function (): void {
    withReminderFixture('2026-07-15', function (ReminderContext $ctx): void {
        Notification::fake();
        event(new ServiceAssigned((int) $ctx->service->getKey(), $ctx->staff->getKey()));
        event(new ClosureRequested((int) $ctx->cycle->getKey()));

        expect(remindedTypes($ctx->staff))->toBe(['service_assigned'])
            ->and(remindedTypes($ctx->admin))->toBe(['closure_requested']);
    });
});

it('warns the client contact about expiring documents unless disabled', function (): void {
    withReminderFixture('2026-07-15', function (ReminderContext $ctx): void {
        $ctx->store->documents = [
            new ClientDocumentData('d1', 'pan', 'PAN card', CarbonImmutable::parse('2026-08-14', 'UTC'), null),
            new ClientDocumentData('d2', 'gst', 'GST certificate', CarbonImmutable::parse('2026-08-20', 'UTC'), null),
        ];

        config()->set('timesheet.services.reminders.document_expiry_enabled', false);
        Notification::fake();
        runReminders();
        expect(remindedTypes($ctx->contact))->toBe([]);

        config()->set('timesheet.services.reminders.document_expiry_enabled', true);
        Notification::fake();
        runReminders();
        $sent = Notification::sent($ctx->contact, ServiceReminder::class)->sole()->toArray($ctx->contact);
        expect($sent['type'])->toBe('client_document_expiring')
            ->and($sent['body'])->toContain('PAN card')->not->toContain('GST certificate');
    });
});

it('lists open document requests in the deadline reminder', function (): void {
    withReminderFixture('2026-07-10', function (ReminderContext $ctx): void {
        app(CycleContentService::class)->requestDocuments($ctx->staff, (int) $ctx->cycle->getKey(), [
            ['document_type' => 'gst', 'label' => 'GST returns June'],
        ]);

        Notification::fake();
        $ctx->at('2026-07-21');
        runReminders();
        $sent = Notification::sent($ctx->contact, ServiceReminder::class)
            ->map(fn (ServiceReminder $n) => $n->toArray($ctx->contact))
            ->firstWhere('type', 'client_deadline_upcoming');
        expect($sent)->not->toBeNull()->and($sent['body'])->toContain('GST returns June');
    });
});

it('flags a stage the morning after its planned date with no actual date', function (): void {
    withReminderFixture('2026-07-16', function (ReminderContext $ctx): void {
        CycleStage::factory()->create(['cycle_id' => $ctx->cycle->getKey(), 'planned_date' => '2026-07-15', 'original_planned_date' => '2026-07-15']);
        CycleStage::factory()->create(['cycle_id' => $ctx->cycle->getKey(), 'position' => 2, 'planned_date' => '2026-07-15', 'original_planned_date' => '2026-07-15', 'actual_date' => '2026-07-15', 'status' => StageStatus::Done]);

        Notification::fake();
        runReminders();
        expect(remindedTypes($ctx->staff))->toBe(['stage_stale']);

        Notification::fake();
        $ctx->at('2026-07-17');
        runReminders();
        expect(remindedTypes($ctx->staff))->toBe([]);
    });
});

it('uses template reminder settings over config defaults', function (): void {
    withReminderFixture('2026-07-18', function (ReminderContext $ctx): void {
        $template = ServiceTemplate::factory()->create(['reminder_settings' => ['due_approaching' => [10]]]);
        $ctx->service->forceFill(['template_id' => $template->getKey()])->save();

        Notification::fake();
        runReminders();
        expect(remindedTypes($ctx->staff))->toBe(['due_approaching']);
    });
});

it('skips mail for recipients without an email address', function (): void {
    withReminderFixture('2026-07-13', function (ReminderContext $ctx): void {
        $ctx->staff->forceFill(['email' => null])->save();
        Notification::fake();
        runReminders();

        Notification::assertSentTo($ctx->staff, ServiceReminder::class, fn ($n, array $channels) => $channels === ['database']);
        Notification::assertSentTo($ctx->contact, ServiceReminder::class, fn ($n, array $channels) => $channels === ['database', 'mail']);
    });
});

it('marks only staff reminders as snoozable', function (): void {
    $snoozable = array_values(array_map(fn (ReminderType $t) => $t->value, array_filter(ReminderType::cases(), fn (ReminderType $t) => $t->isSnoozable())));

    expect($snoozable)->toBe(['due_approaching', 'stage_stale', 'client_info_pending'])
        ->and(ReminderType::cases())->toHaveCount(11);
});

it('skips client reminders when the client has no contact', function (): void {
    withReminderFixture('2026-07-13', function (ReminderContext $ctx): void {
        DB::table('timesheet_client_contacts')->delete();
        Notification::fake();
        runReminders();
        expect(remindedTypes($ctx->contact))->toBe([])
            ->and(remindedTypes($ctx->staff))->toBe(['due_approaching']);
        expect(DatabaseNotification::query()->count())->toBe(0);
    });
});

it('keeps reminding staff about a delayed stage awaiting client information', function (): void {
    withReminderFixture('2026-07-15', function (ReminderContext $ctx): void {
        CycleStage::factory()->create([
            'cycle_id' => $ctx->cycle->getKey(), 'awaits_client' => AwaitsClient::Information, 'status' => StageStatus::Delayed,
            'planned_date' => '2026-07-10', 'original_planned_date' => '2026-07-10', 'updated_at' => '2026-07-12 09:00:00',
        ]);

        Notification::fake();
        runReminders();
        expect(remindedTypes($ctx->staff))->toBe(['client_info_pending']);
    });
});

it('reminds the client about staggered document requests at most once per interval', function (): void {
    withReminderFixture('2026-07-15', function (ReminderContext $ctx): void {
        foreach (['2026-07-15' => 'pan', '2026-07-16' => 'gst', '2026-07-17' => 'pan'] as $day => $type) {
            $ctx->at($day);
            app(CycleContentService::class)->requestDocuments($ctx->staff, (int) $ctx->cycle->getKey(), [
                ['document_type' => $type, 'label' => 'Requested on '.$day],
            ]);
        }

        $sentOn = [];
        foreach (['2026-07-18', '2026-07-19', '2026-07-20', '2026-07-21', '2026-07-22', '2026-07-23'] as $day) {
            Notification::fake();
            $ctx->at($day);
            runReminders();
            if (in_array('client_documents_requested', remindedTypes($ctx->contact), true)) {
                $sentOn[] = $day;
            }
        }

        expect($sentOn)->toBe(['2026-07-20', '2026-07-23']);
    });
});

it('puts a long-lived signed link into the filed notification and keeps in-page links short', function (): void {
    withReminderFixture('2026-07-15', function (ReminderContext $ctx): void {
        Storage::fake('local');
        $this->travelTo(CarbonImmutable::parse('2026-07-15 09:00:00', 'UTC'));
        app()->instance(DeliverablePublisher::class, app(LocalDeliverablePublisher::class));
        $expires = fn (?string $url): int => (int) Arr::get(Uri::of((string) $url)->query()->all(), 'expires');

        Notification::fake();
        app(CycleContentService::class)->uploadFile($ctx->staff, (int) $ctx->cycle->getKey(), DeliverableKind::Deliverable, 'Filed return', UploadedFile::fake()->create('filed.pdf'));
        $sent = Notification::sent($ctx->contact, ServiceReminder::class)->sole()->toArray($ctx->contact);
        $reference = (string) CycleDeliverable::query()->sole()->getAttribute('host_reference');

        expect($expires($sent['url']))->toBe(now()->addMinutes(10080)->getTimestamp())
            ->and($expires(app(DeliverablePublisher::class)->url($reference)))->toBe(now()->addMinutes(15)->getTimestamp());

        config()->set('timesheet.services.notification_link_ttl_minutes', 60);
        expect($expires(app(LocalDeliverablePublisher::class)->notificationUrl($reference)))->toBe(now()->addMinutes(60)->getTimestamp());
    });
});

it('groups document reminders for all of a client\'s services into one per interval', function (): void {
    withReminderFixture('2026-07-15', function (ReminderContext $ctx): void {
        $ctx->service->forceFill(['name' => 'VAT return'])->save();
        $tax = ClientService::factory()->create(['client_id' => $ctx->client->getKey(), 'assigned_user_id' => $ctx->staff->getKey(), 'name' => 'Corporate tax']);
        $taxCycle = ServiceCycle::factory()->create([
            'client_service_id' => $tax->getKey(), 'period_label' => 'FY 2026',
            'due_date' => '2026-09-30', 'original_due_date' => '2026-09-30',
        ]);
        $content = app(CycleContentService::class);
        $content->requestDocuments($ctx->staff, (int) $ctx->cycle->getKey(), [['document_type' => 'pan', 'label' => 'PAN card']]);
        $ctx->at('2026-07-16');
        $content->requestDocuments($ctx->staff, (int) $taxCycle->getKey(), [['document_type' => 'gst', 'label' => 'GST certificate']]);

        $reminders = function () use ($ctx): array {
            return Notification::sent($ctx->contact, ServiceReminder::class)
                ->map(fn (ServiceReminder $n): array => $n->toArray($ctx->contact))
                ->filter(fn (array $data): bool => $data['type'] === 'client_documents_requested')->values()->all();
        };

        Notification::fake();
        $ctx->at('2026-07-18');
        runReminders();
        expect($reminders())->toBe([]);

        Notification::fake();
        $ctx->at('2026-07-19');
        runReminders();
        $sent = $reminders();
        expect($sent)->toHaveCount(1)
            ->and($sent[0]['subject_type'])->toBe('Client')
            ->and($sent[0]['body'])->toContain('VAT return (Q3 2026): PAN card')
            ->and($sent[0]['body'])->toContain('Corporate tax (FY 2026): GST certificate');

        Notification::fake();
        runReminders();
        expect($reminders())->toBe([]);

        foreach (['2026-07-20', '2026-07-21'] as $day) {
            Notification::fake();
            $ctx->at($day);
            runReminders();
            expect($reminders())->toBe([]);
        }

        Notification::fake();
        $ctx->at('2026-07-22');
        runReminders();
        expect($reminders())->toHaveCount(1);
    });
});

it('reminds a shared contact about each of their companies', function (): void {
    withReminderFixture('2026-07-01', function (ReminderContext $ctx): void {
        $second = Client::factory()->create(['name' => 'Second company']);
        DB::table('timesheet_client_contacts')->insert(['client_id' => $second->getKey(), 'user_id' => $ctx->contact->getKey()]);
        $service = ClientService::factory()->create(['client_id' => $second->getKey(), 'assigned_user_id' => $ctx->staff->getKey()]);
        $cycle = ServiceCycle::factory()->create(['client_service_id' => $service->getKey()]);
        foreach ([$ctx->cycle, $cycle] as $open) {
            app(CycleContentService::class)->requestDocuments($ctx->staff, (int) $ctx->cycle->getKey(), [['document_type' => 'pan', 'label' => 'PAN']]);
            if ($open->is($cycle)) {
                DB::table('timesheet_document_requests')->where('id', DB::table('timesheet_document_requests')->max('id'))->update(['cycle_id' => $cycle->getKey()]);
            }
        }

        foreach (['2026-07-04' => 2, '2026-07-05' => 0, '2026-07-07' => 2] as $day => $expected) {
            Notification::fake();
            $ctx->at($day);
            runReminders();
            $subjects = Notification::sent($ctx->contact, ServiceReminder::class)
                ->filter(fn (ServiceReminder $n): bool => $n->type === ReminderType::ClientDocumentsRequested)->pluck('subjectId')->unique();
            expect($subjects)->toHaveCount($expected);
        }
    });
});

it('retries a failed email without repeating the in-app notification', function (): void {
    withReminderFixture('2026-07-13', function (ReminderContext $ctx): void {
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1]);
        runReminders();
        runReminders();
        expect(DatabaseNotification::query()->where('notifiable_id', $ctx->staff->getKey())->count())->toBe(1)
            ->and(ReminderLog::query()->count())->toBe(0);

        config()->set('mail.default', 'array');
        runReminders();
        expect(DatabaseNotification::query()->where('notifiable_id', $ctx->staff->getKey())->count())->toBe(1)
            ->and(ReminderLog::query()->where('recipient_id', $ctx->staff->getKey())->count())->toBe(1)
            ->and(app('mailer')->getSymfonyTransport()->messages())->toHaveCount(2);
    });
});
