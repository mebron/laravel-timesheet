<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Contracts\Services\ClientDirectory;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Data\Services\ClientDocumentData;
use Mebron\Timesheet\Data\Services\OnboardingData;
use Mebron\Timesheet\Data\Services\TemplateData;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Events\Services\DocumentsRequested;
use Mebron\Timesheet\Events\Services\ServiceAssigned;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Notifications\Services\ServiceReminder;
use Mebron\Timesheet\Services\ClientServices\CycleFactory;
use Mebron\Timesheet\Services\ClientServices\OnboardingService;
use Mebron\Timesheet\Services\ClientServices\TemplateService;
use Mebron\Timesheet\Support\Services\PeriodCalculator;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

final class OnboardingFakeDocuments implements DocumentStore
{
    /** @param list<ClientDocumentData> $documents */
    public function __construct(public array $documents = []) {}

    public function types(): array
    {
        return ['trade_licence' => 'Trade licence', 'vat_certificate' => 'VAT certificate', 'other' => 'Other'];
    }

    public function forClient(Client $client): array
    {
        return $this->documents;
    }

    public function store(Client $client, string $type, UploadedFile $file, ?CarbonImmutable $expiresOn, Authenticatable $actor): string
    {
        return 'ref';
    }
}

final class OnboardingFakeDirectory implements ClientDirectory
{
    /** @var list<string|int> */
    public array $resolved = [];

    public function search(string $term, int $limit = 50): array
    {
        return [];
    }

    public function resolve(string|int $hostKey, Authenticatable $actor): Client
    {
        $this->resolved[] = $hostKey;

        return Client::factory()->create(['name' => 'Host client '.$hostKey]);
    }

    public function all(): iterable
    {
        return [];
    }
}

function onboardingTemplate(Authenticatable $manager, array $override = []): ServiceTemplate
{
    return app(TemplateService::class)->save($manager, null, TemplateData::fromArray($override + [
        'name' => 'VAT return',
        'code' => 'VAT',
        'frequency' => 'quarterly',
        'due_rule' => ['anchor' => 'period_end', 'offset' => 28, 'unit' => 'days'],
        'fields' => [
            ['key' => 'trn', 'label' => 'TRN', 'type' => 'text', 'required' => true],
            ['key' => 'turnover', 'label' => 'Turnover', 'type' => 'number'],
            ['key' => 'registered_on', 'label' => 'Registered on', 'type' => 'date'],
            ['key' => 'scheme', 'label' => 'Scheme', 'type' => 'select', 'options' => ['standard', 'flat']],
            ['key' => 'group', 'label' => 'Group', 'type' => 'boolean'],
        ],
        'stages' => [
            ['name' => 'Information requested', 'offset_days' => null, 'awaits_client' => 'information'],
            ['name' => 'Preparation', 'offset_days' => null],
            ['name' => 'Review', 'offset_days' => -7],
            ['name' => 'Filed / submitted', 'offset_days' => -2, 'is_filing' => true],
        ],
        'documents' => [
            ['document_type' => 'trade_licence', 'label' => 'Trade licence'],
            ['document_type' => 'vat_certificate', 'label' => 'VAT certificate'],
        ],
    ]));
}

/** @param array<string, mixed> $override */
function onboardingInput(ServiceTemplate $template, Client $client, Authenticatable $assignee, array $override = []): array
{
    return $override + [
        'client_id' => $client->getKey(),
        'template_id' => $template->getKey(),
        'start_date' => '2026-04-01',
        'assigned_user_id' => $assignee->getKey(),
        'field_values' => ['trn' => '100200300400500'],
    ];
}

function withOnboardingFixture(Closure $test, array $documents = []): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $store = new OnboardingFakeDocuments($documents);
        app()->instance(DocumentStore::class, $store);
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-05-10 09:00:00', 'UTC')));
        $manager = $fixture->employee();
        $staff = $fixture->employee();
        $reviewer = $fixture->employee();
        Gate::define('timesheet.services.manage', fn ($actor) => $actor->is($manager));
        $template = onboardingTemplate($manager);
        $client = Client::factory()->create(['name' => 'Acme Trading']);
        $test($manager, $staff, $reviewer, $template, $client, $store, $fixture);
    } finally {
        $fixture->down();
    }
}

it('onboards a templated service with its project, first cycle, stages and document requests', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $service = app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff, [
            'reviewer_user_id' => $reviewer->getKey(),
            'referral_partner' => 'Partner Co',
            'remarks' => 'Onboarded in May',
        ])));

        $project = $service->project;
        $task = $project->tasks()->sole();
        $cycle = $service->cycles()->sole();
        $stages = $cycle->stages;
        $review = $stages->firstWhere('name', 'Review');

        expect($service->getAttribute('name'))->toBe('VAT return')
            ->and($service->getAttribute('status'))->toBe(ServiceStatus::Active)
            ->and((int) $service->getAttribute('client_id'))->toBe((int) $client->getKey())
            ->and($service->getAttribute('due_rule'))->toBe(['anchor' => 'period_end', 'offset' => 28, 'unit' => 'days'])
            ->and($service->getAttribute('field_values'))->toBe(['trn' => '100200300400500'])
            ->and($service->getAttribute('referral_partner'))->toBe('Partner Co')
            ->and($project->getAttribute('code'))->toBe('SVC-'.$service->getKey())
            ->and($project->getAttribute('name'))->toBe('VAT return – Acme Trading')
            ->and((int) $project->getAttribute('client_id'))->toBe((int) $client->getKey())
            ->and($task->getAttribute('name'))->toBe('Service work')
            ->and($task->getAttribute('code'))->toBe('WORK')
            ->and($project->users()->pluck('employee_number')->map(fn ($id) => (int) $id)->sort()->values()->all())
            ->toBe([(int) $staff->getKey(), (int) $reviewer->getKey()])
            ->and($task->users()->pluck('employee_number')->map(fn ($id) => (int) $id)->sort()->values()->all())
            ->toBe([(int) $staff->getKey(), (int) $reviewer->getKey()])
            ->and($cycle->getAttribute('period_label'))->toBe('Q2 2026')
            ->and($cycle->getAttribute('period_start')->toDateString())->toBe('2026-04-01')
            ->and($cycle->getAttribute('period_end')->toDateString())->toBe('2026-06-30')
            ->and($cycle->getAttribute('due_date')->toDateString())->toBe('2026-07-28')
            ->and($cycle->getAttribute('original_due_date')->toDateString())->toBe('2026-07-28')
            ->and($cycle->getAttribute('status'))->toBe(CycleStatus::Open)
            ->and($stages->pluck('name')->all())->toBe(['Information requested', 'Preparation', 'Review', 'Filed / submitted'])
            ->and($stages->pluck('position')->all())->toBe([0, 1, 2, 3])
            ->and($stages->pluck('status')->unique()->all())->toBe([StageStatus::Pending])
            ->and($review->getAttribute('planned_date')->toDateString())->toBe('2026-07-21')
            ->and($review->getAttribute('original_planned_date')->toDateString())->toBe('2026-07-21')
            ->and($stages->first()->getAttribute('planned_date'))->toBeNull()
            ->and($stages->where('is_filing', true)->sole()->getAttribute('name'))->toBe('Filed / submitted')
            ->and($cycle->documentRequests->pluck('document_type')->all())->toBe(['trade_licence', 'vat_certificate'])
            ->and(AuditEvent::query()->where('subject_type', 'ClientService')->where('subject_id', $service->getKey())->where('event', 'created')->exists())->toBeTrue()
            ->and(AuditEvent::query()->where('subject_type', 'Project')->where('subject_id', $project->getKey())->where('event', 'created')->exists())->toBeTrue();
    });
});

it('previews the first period, due date and stage dates without writing', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $preview = app(OnboardingService::class)->preview(OnboardingData::fromArray(onboardingInput($template, $client, $staff, ['start_date' => '2026-05-15'])));

        expect($preview['period']->label)->toBe('Q2 2026')
            ->and($preview['due_date']->toDateString())->toBe('2026-07-28')
            ->and(array_column($preview['stages'], 'name'))->toBe(['Information requested', 'Preparation', 'Review', 'Filed / submitted'])
            ->and($preview['stages'][2]['planned_date']->toDateString())->toBe('2026-07-21')
            ->and(ClientService::query()->exists())->toBeFalse()
            ->and(Project::query()->where('code', 'like', 'SVC-%')->exists())->toBeFalse();
    });
});

it('requires an eligible assignee', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $input = onboardingInput($template, $client, $staff);
        unset($input['assigned_user_id']);

        expect(fn () => OnboardingData::fromArray($input))->toThrow(ValidationException::class)
            ->and(fn () => app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff, ['assigned_user_id' => 999999]))))
            ->toThrow(ValidationException::class)
            ->and(ClientService::query()->exists())->toBeFalse();
    });
});

it('validates custom field values against the template', function (array $values): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client) use ($values): void {
        expect(fn () => app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff, ['field_values' => $values]))))
            ->toThrow(ValidationException::class)
            ->and(ClientService::query()->exists())->toBeFalse()
            ->and(Project::query()->where('code', 'like', 'SVC-%')->exists())->toBeFalse();
    });
})->with([
    'required missing' => [['turnover' => 10]],
    'number' => [['trn' => 'x', 'turnover' => 'lots']],
    'date' => [['trn' => 'x', 'registered_on' => '15/04/2026']],
    'select' => [['trn' => 'x', 'scheme' => 'other']],
    'boolean' => [['trn' => 'x', 'group' => 'yes']],
    'unknown key' => [['trn' => 'x', 'colour' => 'blue']],
]);

it('accepts well-typed field values', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $values = ['trn' => 'x', 'turnover' => 12.5, 'registered_on' => '2026-04-15', 'scheme' => 'flat', 'group' => true];
        $service = app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff, ['field_values' => $values])));

        expect($service->getAttribute('field_values'))->toBe($values);
    });
});

it('rejects a duplicate service for the same client and period', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $service = app(OnboardingService::class);
        $service->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff)));

        expect(fn () => $service->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff, ['start_date' => '2026-06-30']))))
            ->toThrow(DomainException::class, 'duplicate_service')
            ->and(ClientService::query()->count())->toBe(1);

        $other = Client::factory()->create();
        $service->create($manager, OnboardingData::fromArray(onboardingInput($template, $other, $staff)));
        $service->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff, ['start_date' => '2026-07-01'])));

        expect(ClientService::query()->count())->toBe(3);
    });
});

it('rejects a duplicate custom service by name', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $custom = [
            'client_id' => $client->getKey(),
            'name' => 'Bookkeeping clean-up',
            'frequency' => 'one_off',
            'start_date' => '2026-05-01',
            'assigned_user_id' => $staff->getKey(),
            'due_date' => '2026-06-15',
            'stages' => [['name' => 'Work', 'is_filing' => true]],
        ];
        $service = app(OnboardingService::class);
        $service->create($manager, OnboardingData::fromArray($custom));

        expect(fn () => $service->create($manager, OnboardingData::fromArray($custom)))->toThrow(DomainException::class, 'duplicate_service');

        $service->create($manager, OnboardingData::fromArray(['name' => 'Payroll set-up'] + $custom));
        expect(ClientService::query()->count())->toBe(2);
    });
});

it('does not request documents already valid on file at the due date', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $service = app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff)));
        $requests = DocumentRequest::query()->get();

        expect($requests->pluck('document_type')->all())->toBe(['vat_certificate'])
            ->and($requests->first()->getAttribute('label'))->toBe('VAT certificate')
            ->and($requests->first()->getAttribute('is_renewal'))->toBeTrue()
            ->and($requests->first()->getAttribute('requested_at')->toDateTimeString())->toBe('2026-05-10 09:00:00')
            ->and((int) $requests->first()->getAttribute('cycle_id'))->toBe((int) $service->cycles()->sole()->getKey());
    }, [
        new ClientDocumentData('d1', 'trade_licence', 'Trade licence', CarbonImmutable::parse('2026-12-31'), null),
        new ClientDocumentData('d2', 'vat_certificate', 'VAT certificate', CarbonImmutable::parse('2026-07-27'), null),
    ]);
});

it('treats undated documents as valid and other-type documents as never satisfying the checklist', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $template = onboardingTemplate($manager, [
            'name' => 'Misc', 'code' => 'MISC',
            'documents' => [
                ['document_type' => 'trade_licence', 'label' => 'Trade licence'],
                ['document_type' => 'other', 'label' => 'Other'],
            ],
        ]);
        app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff)));

        expect(DocumentRequest::query()->pluck('document_type')->all())->toBe(['other']);
    }, [
        new ClientDocumentData('d1', 'trade_licence', 'Trade licence', null, null),
        new ClientDocumentData('d2', 'other', 'Other', null, null),
    ]);
});

it('dispatches ServiceAssigned only after the transaction commits', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        Event::fake([ServiceAssigned::class]);

        $service = DB::transaction(function () use ($manager, $staff, $template, $client): ClientService {
            $service = app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff)));
            Event::assertNotDispatched(ServiceAssigned::class);

            return $service;
        });

        Event::assertDispatched(ServiceAssigned::class, fn (ServiceAssigned $event): bool => $event->serviceId === (int) $service->getKey()
            && (int) $event->assigneeId === (int) $staff->getKey());
    });
});

it('does not dispatch ServiceAssigned when onboarding fails', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        Event::fake([ServiceAssigned::class]);
        $client->forceFill(['archived_at' => now('UTC')])->save();

        expect(fn () => app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff))))
            ->toThrow(DomainException::class);
        Event::assertNotDispatched(ServiceAssigned::class);
        expect(ClientService::query()->exists())->toBeFalse();
    });
});

it('accepts custom stages without a template and an admin-entered due date', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $service = app(OnboardingService::class)->create($manager, OnboardingData::fromArray([
            'client_id' => $client->getKey(),
            'name' => 'Audit support',
            'frequency' => 'one_off',
            'start_date' => '2026-05-01',
            'assigned_user_id' => $staff->getKey(),
            'due_date' => '2026-06-30',
            'stages' => [
                ['name' => 'Collect ledgers', 'offset_days' => -20, 'awaits_client' => 'information'],
                ['name' => 'Fieldwork', 'planned_date' => '2026-06-20'],
                ['name' => 'Report issued', 'is_filing' => true],
            ],
        ]));
        $cycle = $service->cycles()->sole();

        expect($service->getAttribute('template_id'))->toBeNull()
            ->and($service->getAttribute('due_rule'))->toBeNull()
            ->and($cycle->getAttribute('period_label'))->toBe('One-off')
            ->and($cycle->getAttribute('due_date')->toDateString())->toBe('2026-06-30')
            ->and($cycle->stages->map(fn ($stage) => $stage->getAttribute('planned_date')?->toDateString())->all())
            ->toBe(['2026-06-10', '2026-06-20', null])
            ->and($cycle->stages->pluck('is_filing')->all())->toBe([false, false, true])
            ->and($cycle->documentRequests)->toHaveCount(0);
    });
});

it('validates the stage list and the due date', function (array $override): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client) use ($override): void {
        expect(fn () => OnboardingData::fromArray($override + [
            'client_id' => $client->getKey(),
            'name' => 'Audit support',
            'frequency' => 'one_off',
            'start_date' => '2026-05-01',
            'assigned_user_id' => $staff->getKey(),
            'due_date' => '2026-06-30',
            'stages' => [['name' => 'Report issued', 'is_filing' => true]],
        ]))->toThrow(ValidationException::class);
    });
})->with([
    'no stages' => [['stages' => []]],
    'no filing stage' => [['stages' => [['name' => 'Work']]]],
    'two filing stages' => [['stages' => [['name' => 'A', 'is_filing' => true], ['name' => 'B', 'is_filing' => true]]]],
    'no due date and no rule' => [['due_date' => null]],
    'no client' => [['client_id' => null]],
    'client and host key' => [['host_client_key' => 'H1']],
    'end before start' => [['end_date' => '2026-04-01']],
]);

it('rejects a non-manager', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        expect(fn () => app(OnboardingService::class)->create($staff, OnboardingData::fromArray(onboardingInput($template, $client, $staff))))
            ->toThrow(AuthorizationException::class)
            ->and(ClientService::query()->exists())->toBeFalse();
    });
});

it('resolves the client through the host client directory', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $directory = new OnboardingFakeDirectory;
        app()->instance(ClientDirectory::class, $directory);
        $input = onboardingInput($template, $client, $staff, ['host_client_key' => 'H-42']);
        unset($input['client_id']);

        $service = app(OnboardingService::class)->create($manager, OnboardingData::fromArray($input));

        expect($directory->resolved)->toBe(['H-42'])
            ->and($service->client->getAttribute('name'))->toBe('Host client H-42')
            ->and($service->project->getAttribute('name'))->toBe('VAT return – Host client H-42');
    });
});

it('keeps the project name within 255 characters', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $client->forceFill(['name' => str_repeat('C', 255)])->save();
        $service = app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff, ['name' => str_repeat('S', 255)])));

        expect(mb_strlen($service->project->getAttribute('name')))->toBeLessThanOrEqual(255)
            ->and($service->project->getAttribute('name'))->toContain(' – ');
    });
});

it('creates a later cycle from the service rule and template stages', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $service = app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff)));
        $periods = app(PeriodCalculator::class);
        $next = $periods->next(Frequency::Quarterly, $periods->periodContaining(Frequency::Quarterly, CarbonImmutable::parse('2026-04-01')));

        $cycle = app(CycleFactory::class)->create($service, $next);

        expect($cycle->getAttribute('period_label'))->toBe('Q3 2026')
            ->and($cycle->getAttribute('due_date')->toDateString())->toBe('2026-10-28')
            ->and($cycle->stages->firstWhere('name', 'Review')->getAttribute('planned_date')->toDateString())->toBe('2026-10-21')
            ->and($cycle->documentRequests)->toHaveCount(2);
    });
});

it('creates a later cycle for a custom service from the previous cycle', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $service = app(OnboardingService::class)->create($manager, OnboardingData::fromArray([
            'client_id' => $client->getKey(),
            'name' => 'Payroll',
            'frequency' => 'monthly',
            'start_date' => '2026-05-01',
            'assigned_user_id' => $staff->getKey(),
            'due_date' => '2026-06-05',
            'stages' => [['name' => 'Prepare', 'offset_days' => -3], ['name' => 'Paid', 'is_filing' => true]],
        ]));
        $periods = app(PeriodCalculator::class);

        $cycle = app(CycleFactory::class)->create($service, $periods->periodContaining(Frequency::Monthly, CarbonImmutable::parse('2026-06-01')));

        expect($cycle->getAttribute('due_date')->toDateString())->toBe('2026-07-05')
            ->and($cycle->stages->pluck('name')->all())->toBe(['Prepare', 'Paid'])
            ->and($cycle->stages->first()->getAttribute('planned_date')->toDateString())->toBe('2026-07-02');
    });
});

it('flags a request as new when the client has no such document on file', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff)));
        $requests = DocumentRequest::query()->orderBy('document_type')->get();

        expect($requests->pluck('document_type')->all())->toBe(['trade_licence', 'vat_certificate'])
            ->and($requests->firstWhere('document_type', 'trade_licence')->getAttribute('is_renewal'))->toBeFalse()
            ->and($requests->firstWhere('document_type', 'vat_certificate')->getAttribute('is_renewal'))->toBeTrue();
    }, [
        new ClientDocumentData('d1', 'vat_certificate', 'VAT certificate', CarbonImmutable::parse('2026-01-31'), null),
    ]);
});

it('rejects onboarding when the client already has a project with the service code', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        Project::factory()->for($client)->create(['code' => 'SVC-1']);

        expect(fn () => app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff))))
            ->toThrow(DomainException::class, 'service_project_code_taken')
            ->and(ClientService::query()->exists())->toBeFalse()
            ->and(Project::query()->where('client_id', $client->getKey())->count())->toBe(1);
    });
});

it('tells the client about checklist document requests created at onboarding, once', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client, $store, $fixture): void {
        $contact = $fixture->employee();
        DB::table('timesheet_client_contacts')->insert(['client_id' => $client->getKey(), 'user_id' => $contact->getKey()]);
        Notification::fake();

        $service = app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff)));

        $sent = Notification::sent($contact, ServiceReminder::class)->map(fn (ServiceReminder $n): string => $n->toArray($contact)['type'])->all();
        expect($sent)->toBe(['client_documents_requested'])
            ->and(DocumentRequest::query()->where('cycle_id', $service->cycles()->sole()->getKey())->count())->toBe(2);
    });
});

it('fires the documents requested event for checklist requests of a generated cycle', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $this->travelTo(CarbonImmutable::parse('2026-05-10 09:00:00', 'UTC'));
        $service = app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff)));
        Event::fake([DocumentsRequested::class]);
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-07-02 09:00:00', 'UTC')));

        $this->artisan('timesheet:services:daily')->assertExitCode(0);

        $q3 = $service->cycles()->reorder('period_start', 'desc')->first();
        $ids = DocumentRequest::query()->where('cycle_id', $q3->getKey())->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        expect($q3->getAttribute('period_label'))->toBe('Q3 2026')->and($ids)->toHaveCount(2);
        Event::assertDispatchedTimes(DocumentsRequested::class, 1);
        Event::assertDispatched(DocumentsRequested::class, fn (DocumentsRequested $e): bool => $e->cycleId === (int) $q3->getKey() && $e->requestIds === $ids);
    });
});

it('does not back-fill cycles that fell due before the service was onboarded', function (): void {
    withOnboardingFixture(function ($manager, $staff, $reviewer, $template, $client): void {
        $now = CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC');
        $this->travelTo($now);
        app()->instance(Clock::class, new TestClock($now));
        Gate::define('timesheet.services.work', fn ($actor) => $actor->is($staff));
        $service = app(OnboardingService::class)->create($manager, OnboardingData::fromArray(onboardingInput($template, $client, $staff, [
            'start_date' => '2024-12-01', 'frequency' => 'monthly',
        ])));

        $this->artisan('timesheet:services:daily')->assertExitCode(0);
        $this->artisan('timesheet:services:daily')->assertExitCode(0);

        $labels = $service->cycles()->pluck('period_label')->all();
        expect($labels)->toBe(['Dec 2024', 'Nov 2026', 'Dec 2026']);

        Notification::fake();
        $this->artisan('timesheet:services:remind')->assertExitCode(0);
        $missed = Notification::sent($staff, ServiceReminder::class)
            ->filter(fn (ServiceReminder $n): bool => $n->toArray($staff)['type'] === 'due_missed')->count();
        expect($missed)->toBe(1);
    });
});
