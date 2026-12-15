<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DeliverableKind;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Events\Services\DeliverablePublished;
use Mebron\Timesheet\Events\Services\DocumentsRequested;
use Mebron\Timesheet\Events\Services\DraftPublished;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleDeliverable;
use Mebron\Timesheet\Models\Services\CycleNote;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\CycleContentService;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

final class ContentFakeStore implements DocumentStore
{
    /** @var list<array{string, string, ?string}> */
    public array $calls = [];

    public function types(): array
    {
        return ['pan' => 'PAN card', 'gst' => 'GST certificate'];
    }

    public function forClient(Client $client): array
    {
        return [];
    }

    public function store(Client $client, string $type, UploadedFile $file, ?CarbonImmutable $expiresOn, Authenticatable $actor): string
    {
        $this->calls[] = [(string) $client->getKey(), $type, $expiresOn?->toDateString()];

        return 'doc-'.count($this->calls);
    }
}

final class ContentFakePublisher implements DeliverablePublisher
{
    /** @var list<array{string, bool}> */
    public array $calls = [];

    public bool $fail = false;

    public function publish(Client $client, UploadedFile $file, string $label, bool $visibleToClient, Authenticatable $actor): string
    {
        if ($this->fail) {
            throw new RuntimeException('publish failed');
        }
        $this->calls[] = [$label, $visibleToClient];

        return 'pub-'.count($this->calls);
    }

    public function url(string $reference): ?string
    {
        return null;
    }
}

function withContentFixture(Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-07-15 09:00:00', 'UTC')));
        $store = new ContentFakeStore;
        $publisher = new ContentFakePublisher;
        app()->instance(DocumentStore::class, $store);
        app()->instance(DeliverablePublisher::class, $publisher);
        $manager = $fixture->employee();
        $staff = $fixture->employee();
        $stranger = $fixture->employee();
        Gate::define('timesheet.services.manage', fn ($actor) => $actor->is($manager));
        Gate::define('timesheet.services.work', fn ($actor) => $actor->is($staff) || $actor->is($stranger));
        $service = ClientService::factory()->create(['assigned_user_id' => $staff->getKey()]);
        $cycle = ServiceCycle::factory()->create(['client_service_id' => $service->getKey()]);
        $test($staff, $stranger, $cycle, $store, $publisher);
    } finally {
        $fixture->down();
    }
}

it('stores a note with the share flag and audits it', function (): void {
    withContentFixture(function ($staff, $stranger, $cycle): void {
        $note = app(CycleContentService::class)->addNote($staff, (int) $cycle->getKey(), '  Called client  ', 'ARN-1', true);

        expect($note)->toBeInstanceOf(CycleNote::class)
            ->and($note->getAttribute('body'))->toBe('Called client')
            ->and($note->getAttribute('share_with_client'))->toBeTrue()
            ->and($note->getAttribute('filing_reference'))->toBe('ARN-1')
            ->and($note->getAttribute('author_id'))->toBe($staff->getKey())
            ->and(AuditEvent::query()->where('subject_type', 'CycleNote')->exists())->toBeTrue();
    });
});

it('validates notes and allows them when closure is requested but not when closed', function (): void {
    withContentFixture(function ($staff, $stranger, $cycle): void {
        $service = app(CycleContentService::class);
        $id = (int) $cycle->getKey();

        expect(fn () => $service->addNote($staff, $id, '   ', null, false))->toThrow(ValidationException::class)
            ->and(fn () => $service->addNote($staff, $id, str_repeat('a', 5001), null, false))->toThrow(ValidationException::class)
            ->and(fn () => $service->addNote($staff, $id, 'ok', str_repeat('a', 256), false))->toThrow(ValidationException::class);

        $cycle->forceFill(['status' => CycleStatus::ClosureRequested])->save();
        $service->addNote($staff, $id, 'Still fine', null, false);

        $cycle->forceFill(['status' => CycleStatus::Closed])->save();
        expect(fn () => $service->addNote($staff, $id, 'Late', null, false))->toThrow(DomainException::class, 'cycle_not_open');
    });
});

it('denies unassigned staff', function (): void {
    withContentFixture(function ($staff, $stranger, $cycle): void {
        $service = app(CycleContentService::class);

        expect(fn () => $service->addNote($stranger, (int) $cycle->getKey(), 'x', null, false))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->requestDocuments($stranger, (int) $cycle->getKey(), [['document_type' => 'pan', 'label' => 'PAN']]))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->uploadFile($stranger, (int) $cycle->getKey(), DeliverableKind::Draft, 'D', UploadedFile::fake()->create('a.pdf', 1)))->toThrow(AuthorizationException::class);
    });
});

it('requests documents and dispatches the event with the request ids', function (): void {
    withContentFixture(function ($staff, $stranger, $cycle): void {
        Event::fake([DocumentsRequested::class]);

        app(CycleContentService::class)->requestDocuments($staff, (int) $cycle->getKey(), [
            ['document_type' => 'pan', 'label' => 'PAN'],
            ['document_type' => 'gst', 'label' => 'GST'],
        ]);

        $ids = DocumentRequest::query()->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();

        expect($ids)->toHaveCount(2)
            ->and(DocumentRequest::query()->first()->getAttribute('status'))->toBe(DocumentRequestStatus::Requested);
        Event::assertDispatched(DocumentsRequested::class, fn ($e) => $e->cycleId === (int) $cycle->getKey() && $e->requestIds === $ids);
    });
});

it('validates document request items and cycle state', function (): void {
    withContentFixture(function ($staff, $stranger, $cycle): void {
        $service = app(CycleContentService::class);
        $id = (int) $cycle->getKey();

        expect(fn () => $service->requestDocuments($staff, $id, []))->toThrow(ValidationException::class)
            ->and(fn () => $service->requestDocuments($staff, $id, [['document_type' => 'nope', 'label' => 'X']]))->toThrow(ValidationException::class)
            ->and(fn () => $service->requestDocuments($staff, $id, [['document_type' => 'pan', 'label' => '']]))->toThrow(ValidationException::class)
            ->and(DocumentRequest::query()->count())->toBe(0);

        $cycle->forceFill(['status' => CycleStatus::ClosureRequested])->save();
        expect(fn () => $service->requestDocuments($staff, $id, [['document_type' => 'pan', 'label' => 'PAN']]))->toThrow(DomainException::class, 'cycle_not_open');
    });
});

it('receives a document through the document store', function (): void {
    withContentFixture(function ($staff, $stranger, $cycle, $store): void {
        $service = app(CycleContentService::class);
        $service->requestDocuments($staff, (int) $cycle->getKey(), [['document_type' => 'pan', 'label' => 'PAN']]);
        $request = DocumentRequest::query()->sole();

        $received = $service->receiveDocument($staff, (int) $request->getKey(), UploadedFile::fake()->create('pan.pdf', 5), CarbonImmutable::parse('2027-01-01', 'UTC'));

        expect($received->getAttribute('status'))->toBe(DocumentRequestStatus::Received)
            ->and($received->getAttribute('host_document_reference'))->toBe('doc-1')
            ->and($received->getAttribute('received_at'))->not->toBeNull()
            ->and($store->calls)->toBe([[(string) $cycle->service->client_id, 'pan', '2027-01-01']]);

        expect(fn () => $service->receiveDocument($staff, (int) $request->getKey(), UploadedFile::fake()->create('pan.pdf', 5), null))
            ->toThrow(DomainException::class, 'document_request_not_open')
            ->and($store->calls)->toHaveCount(1);
    });
});

it('waives a document only with a reason', function (): void {
    withContentFixture(function ($staff, $stranger, $cycle): void {
        $service = app(CycleContentService::class);
        $service->requestDocuments($staff, (int) $cycle->getKey(), [['document_type' => 'pan', 'label' => 'PAN']]);
        $id = (int) DocumentRequest::query()->sole()->getKey();

        expect(fn () => $service->waiveDocument($staff, $id, 'no'))->toThrow(ValidationException::class);

        $service->waiveDocument($staff, $id, 'Already on file');

        expect(DocumentRequest::query()->sole()->getAttribute('status'))->toBe(DocumentRequestStatus::Waived)
            ->and(AuditEvent::query()->where('subject_type', 'DocumentRequest')->where('reason', 'Already on file')->exists())->toBeTrue()
            ->and(fn () => $service->waiveDocument($staff, $id, 'Again please'))->toThrow(DomainException::class, 'document_request_not_open');
    });
});

it('publishes a working file hidden from the client and fires no event', function (): void {
    withContentFixture(function ($staff, $stranger, $cycle, $store, $publisher): void {
        Event::fake([DraftPublished::class, DeliverablePublished::class]);

        $row = app(CycleContentService::class)->uploadFile($staff, (int) $cycle->getKey(), DeliverableKind::WorkingFile, 'Workings', UploadedFile::fake()->create('w.xlsx', 5));

        expect($publisher->calls)->toBe([['Workings', false]])
            ->and($row->getAttribute('kind'))->toBe(DeliverableKind::WorkingFile)
            ->and($row->getAttribute('host_reference'))->toBe('pub-1');
        Event::assertNotDispatched(DraftPublished::class);
        Event::assertNotDispatched(DeliverablePublished::class);
    });
});

it('dispatches DraftPublished for a draft and DeliverablePublished for a deliverable', function (): void {
    withContentFixture(function ($staff, $stranger, $cycle, $store, $publisher): void {
        Event::fake([DraftPublished::class, DeliverablePublished::class]);
        $service = app(CycleContentService::class);

        $draft = $service->uploadFile($staff, (int) $cycle->getKey(), DeliverableKind::Draft, 'Draft', UploadedFile::fake()->create('d.pdf', 5));
        Event::assertDispatched(DraftPublished::class, fn ($e) => $e->deliverableId === (int) $draft->getKey());
        Event::assertNotDispatched(DeliverablePublished::class);

        $final = $service->uploadFile($staff, (int) $cycle->getKey(), DeliverableKind::Deliverable, 'Final', UploadedFile::fake()->create('f.pdf', 5));
        Event::assertDispatched(DeliverablePublished::class, fn ($e) => $e->deliverableId === (int) $final->getKey());

        expect($publisher->calls)->toBe([['Draft', true], ['Final', true]]);
    });
});

it('validates uploads before publishing and publishes nothing on a closed cycle', function (): void {
    withContentFixture(function ($staff, $stranger, $cycle, $store, $publisher): void {
        $service = app(CycleContentService::class);
        $id = (int) $cycle->getKey();
        $file = UploadedFile::fake()->create('d.pdf', 5);

        expect(fn () => $service->uploadFile($staff, $id, DeliverableKind::Draft, '  ', $file))->toThrow(ValidationException::class)
            ->and(fn () => $service->uploadFile($staff, $id, DeliverableKind::Draft, str_repeat('a', 256), $file))->toThrow(ValidationException::class);

        $cycle->forceFill(['status' => CycleStatus::ClosureRequested])->save();
        expect(fn () => $service->uploadFile($staff, $id, DeliverableKind::Draft, 'D', $file))->toThrow(DomainException::class, 'cycle_not_open')
            ->and($publisher->calls)->toBe([])
            ->and(CycleDeliverable::query()->count())->toBe(0);
    });
});

it('leaves no row when the publisher fails', function (): void {
    withContentFixture(function ($staff, $stranger, $cycle, $store, $publisher): void {
        $publisher->fail = true;

        expect(fn () => app(CycleContentService::class)->uploadFile($staff, (int) $cycle->getKey(), DeliverableKind::Draft, 'D', UploadedFile::fake()->create('d.pdf', 5)))
            ->toThrow(RuntimeException::class)
            ->and(CycleDeliverable::query()->count())->toBe(0);
    });
});
