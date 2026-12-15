<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Data\Services\TemplateData;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Services\ClientServices\ServiceAccess;
use Mebron\Timesheet\Services\ClientServices\TemplateService;
use Mebron\Timesheet\Tests\RecordsFixture;

/** @return array<string, mixed> */
function vatTemplate(array $override = []): array
{
    $stage = fn (string $name, ?int $offset, bool $filing = false, ?string $awaits = null): array => [
        'name' => $name, 'offset_days' => $offset, 'is_filing' => $filing, 'awaits_client' => $awaits,
    ];

    return $override + [
        'name' => 'VAT return',
        'code' => 'VAT',
        'frequency' => 'quarterly',
        'description' => 'Quarterly VAT',
        'is_custom' => false,
        'due_rule' => ['anchor' => 'period_end', 'offset' => 28, 'unit' => 'days'],
        'fields' => [
            ['key' => 'trn', 'label' => 'TRN', 'type' => 'text', 'required' => true],
            ['key' => 'scheme', 'label' => 'Scheme', 'type' => 'select', 'options' => ['standard', 'flat'], 'required' => false],
        ],
        'stages' => [
            $stage('Information requested', null, false, 'information'),
            $stage('Data received', null),
            $stage('Preparation', null),
            $stage('Review', -7),
            $stage('Client approval', -5, false, 'approval'),
            $stage('Filed / submitted', -2, true),
            $stage('Closed', null),
        ],
        'documents' => [['document_type' => 'trade_licence', 'label' => 'Trade licence', 'required' => true]],
        'reminder_settings' => ['due_approaching' => [10, 3]],
    ];
}

function withTemplateFixture(Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        config()->set('timesheet.services.document_types', ['trade_licence' => 'Trade licence']);
        $manager = $fixture->employee();
        $other = $fixture->employee();
        Gate::define('timesheet.services.manage', fn ($actor) => $actor->is($manager));
        $test($manager, $other);
    } finally {
        $fixture->down();
    }
}

it('rejects a non-manager', function (): void {
    withTemplateFixture(function ($manager, $other): void {
        expect(fn () => app(TemplateService::class)->save($other, null, TemplateData::fromArray(vatTemplate())))
            ->toThrow(AuthorizationException::class);
    });
});

it('saves a VAT template with fields, stages and documents and audits it', function (): void {
    withTemplateFixture(function ($manager): void {
        $template = app(TemplateService::class)->save($manager, null, TemplateData::fromArray(vatTemplate()));

        expect($template->fields)->toHaveCount(2)
            ->and($template->stages->pluck('offset_days')->all())->toBe([null, null, null, -7, -5, -2, null])
            ->and($template->stages->pluck('position')->all())->toBe([0, 1, 2, 3, 4, 5, 6])
            ->and($template->stages->firstWhere('is_filing', true)->name)->toBe('Filed / submitted')
            ->and($template->stages[0]->awaits_client)->toBe(AwaitsClient::Information)
            ->and($template->stages[4]->awaits_client)->toBe(AwaitsClient::Approval)
            ->and($template->documents)->toHaveCount(1)
            ->and($template->fields[1]->options)->toBe(['standard', 'flat'])
            ->and($template->reminder_settings)->toBe(['due_approaching' => [10, 3]])
            ->and(AuditEvent::query()->where('subject_type', 'ServiceTemplate')->where('event', 'created')->count())->toBe(1);
    });
});

it('replaces child rows on a second save and audits an update', function (): void {
    withTemplateFixture(function ($manager): void {
        $service = app(TemplateService::class);
        $template = $service->save($manager, null, TemplateData::fromArray(vatTemplate()));

        $changed = vatTemplate(['stages' => [
            ['name' => 'Start', 'offset_days' => null, 'is_filing' => false, 'awaits_client' => null],
            ['name' => 'File', 'offset_days' => -1, 'is_filing' => true, 'awaits_client' => null],
        ], 'fields' => [], 'documents' => []]);
        $service->save($manager, (int) $template->getKey(), TemplateData::fromArray($changed, (int) $template->getKey()));

        $fresh = ServiceTemplate::query()->findOrFail($template->getKey());
        expect($fresh->stages->pluck('name')->all())->toBe(['Start', 'File'])
            ->and($fresh->fields)->toHaveCount(0)
            ->and($fresh->documents)->toHaveCount(0)
            ->and(ServiceTemplate::query()->count())->toBe(1)
            ->and(AuditEvent::query()->where('subject_type', 'ServiceTemplate')->where('event', 'updated')->count())->toBe(1);
    });
});

it('rejects zero or two filing stages', function (): void {
    withTemplateFixture(function (): void {
        $stages = vatTemplate()['stages'];
        $none = array_map(fn ($s) => ['is_filing' => false] + $s, $stages);
        $two = $stages;
        $two[0]['is_filing'] = true;

        expect(fn () => TemplateData::fromArray(vatTemplate(['stages' => $none])))->toThrow(ValidationException::class)
            ->and(fn () => TemplateData::fromArray(vatTemplate(['stages' => $two])))->toThrow(ValidationException::class)
            ->and(fn () => TemplateData::fromArray(vatTemplate(['stages' => []])))->toThrow(ValidationException::class);
    });
});

it('rejects a select field without options', function (): void {
    withTemplateFixture(function (): void {
        $fields = [['key' => 'scheme', 'label' => 'Scheme', 'type' => 'select', 'required' => false]];

        expect(fn () => TemplateData::fromArray(vatTemplate(['fields' => $fields])))->toThrow(ValidationException::class);
    });
});

it('rejects an unknown document type, bad keys, duplicate codes and unknown reminder keys', function (): void {
    withTemplateFixture(function ($manager): void {
        $docs = [['document_type' => 'passport', 'label' => 'Passport', 'required' => true]];
        $badKey = [['key' => 'Bad Key', 'label' => 'X', 'type' => 'text', 'required' => false]];

        expect(fn () => TemplateData::fromArray(vatTemplate(['documents' => $docs])))->toThrow(ValidationException::class)
            ->and(fn () => TemplateData::fromArray(vatTemplate(['fields' => $badKey])))->toThrow(ValidationException::class)
            ->and(fn () => TemplateData::fromArray(vatTemplate(['reminder_settings' => ['nope' => 1]])))->toThrow(ValidationException::class)
            ->and(fn () => TemplateData::fromArray(vatTemplate(['due_rule' => ['anchor' => 'x', 'offset' => 1, 'unit' => 'days']])))->toThrow(ValidationException::class);

        app(TemplateService::class)->save($manager, null, TemplateData::fromArray(vatTemplate()));
        expect(fn () => TemplateData::fromArray(vatTemplate()))->toThrow(ValidationException::class);
    });
});

it('archives a template', function (): void {
    withTemplateFixture(function ($manager, $other): void {
        $service = app(TemplateService::class);
        $template = $service->save($manager, null, TemplateData::fromArray(vatTemplate()));

        expect(fn () => $service->archive($other, (int) $template->getKey()))->toThrow(AuthorizationException::class);
        $service->archive($manager, (int) $template->getKey());

        expect(ServiceTemplate::query()->findOrFail($template->getKey())->archived_at)->not->toBeNull()
            ->and(AuditEvent::query()->where('event', 'archived')->count())->toBe(1);
    });
});

it('answers access questions and lists admins', function (): void {
    withTemplateFixture(function ($manager, $other): void {
        $access = app(ServiceAccess::class);
        Gate::define('timesheet.services.work', fn () => true);

        expect($access->canManage($manager))->toBeTrue()
            ->and($access->canManage($other))->toBeFalse()
            ->and($access->canWork($other))->toBeTrue()
            ->and($access->canReport($other))->toBeFalse()
            ->and(fn () => $access->authorizeManage($other))->toThrow(AuthorizationException::class);
    });
});

it('scopes work to assignee or reviewer and recognises contacts and admins', function (): void {
    withTemplateFixture(function ($manager, $other): void {
        $access = app(ServiceAccess::class);
        Gate::define('timesheet.services.work', fn () => true);
        $reviewer = (new RecordsFixture)->employee();
        $stranger = (new RecordsFixture)->employee();
        $client = Client::factory()->create();
        $service = ClientService::factory()->create([
            'client_id' => $client->getKey(), 'assigned_user_id' => $other->getKey(), 'reviewer_user_id' => $reviewer->getKey(),
        ]);
        DB::table('timesheet_client_contacts')->insert(['client_id' => $client->getKey(), 'user_id' => $stranger->getKey()]);

        expect($access->worksOn($other, $service))->toBeTrue()
            ->and($access->worksOn($reviewer, $service))->toBeTrue()
            ->and($access->worksOn($manager, $service))->toBeTrue()
            ->and($access->worksOn($stranger, $service))->toBeFalse()
            ->and($access->worksOnClient($other, $client))->toBeTrue()
            ->and($access->worksOnClient($stranger, $client))->toBeFalse()
            ->and($access->isContactOf($stranger, $client))->toBeTrue()
            ->and($access->isContactOf($other, $client))->toBeFalse()
            ->and(fn () => $access->authorizeWork($stranger, $service))->toThrow(AuthorizationException::class)
            ->and($access->admins()->map->getKey()->all())->toBe([$manager->getKey()]);
    });
});

it('treats an empty due rule or an empty anchor as no due rule', function (): void {
    withTemplateFixture(function (): void {
        expect(TemplateData::fromArray(vatTemplate(['due_rule' => [], 'code' => 'A']))->dueRule)->toBeNull()
            ->and(TemplateData::fromArray(vatTemplate(['due_rule' => ['anchor' => null, 'offset' => null, 'unit' => null], 'code' => 'B']))->dueRule)->toBeNull()
            ->and(TemplateData::fromArray(vatTemplate(['due_rule' => ['anchor' => '', 'offset' => '', 'unit' => ''], 'code' => 'C']))->dueRule)->toBeNull();
    });
});

it('stores reminder overrides as integers and rejects non-numeric values', function (): void {
    withTemplateFixture(function (): void {
        $data = TemplateData::fromArray(vatTemplate(['reminder_settings' => [
            'client_info_pending_every' => '3',
            'due_approaching' => '15, 7,2',
            'client_deadline_upcoming' => ['15', '7'],
            'client_document_expiring' => '5',
            'document_expiry_enabled' => 'false',
        ]]));

        $stored = $data->reminderSettings;
        ksort($stored);
        expect($stored)->toBe([
            'client_deadline_upcoming' => [15, 7],
            'client_document_expiring' => [5],
            'client_info_pending_every' => 3,
            'document_expiry_enabled' => false,
            'due_approaching' => [15, 7, 2],
        ]);

        foreach (['abc', '3.5', '0', '1,x', ''] as $bad) {
            expect(fn () => TemplateData::fromArray(vatTemplate(['reminder_settings' => ['due_approaching' => $bad]])))
                ->toThrow(ValidationException::class);
        }
        expect(fn () => TemplateData::fromArray(vatTemplate(['reminder_settings' => ['client_info_pending_every' => 'soon']])))
            ->toThrow(ValidationException::class);
    });
});
