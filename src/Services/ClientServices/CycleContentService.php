<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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
use Mebron\Timesheet\Models\Services\CycleDeliverable;
use Mebron\Timesheet\Models\Services\CycleNote;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\AuditLog;
use Mebron\Timesheet\Services\WriteRateLimiter;

final readonly class CycleContentService
{
    private const int MAX_BODY = 5000;

    private const int MAX_STRING = 255;

    private const int MIN_REASON = 3;

    public function __construct(
        private ServiceAccess $access,
        private AuditLog $audit,
        private WriteRateLimiter $rateLimiter,
        private Clock $clock,
        private DocumentStore $documents,
        private DeliverablePublisher $publisher,
    ) {}

    public function addNote(Authenticatable $actor, int $cycleId, string $body, ?string $filingReference, bool $shareWithClient): CycleNote
    {
        $this->authorizeCycle($actor, $cycleId);

        $body = trim($body);
        $filingReference = $filingReference === null ? null : trim($filingReference);
        $filingReference = $filingReference === '' ? null : $filingReference;

        if ($body === '' || mb_strlen($body) > self::MAX_BODY) {
            throw ValidationException::withMessages(['body' => 'A note is required and may not exceed '.self::MAX_BODY.' characters.']);
        }

        if ($filingReference !== null && mb_strlen($filingReference) > self::MAX_STRING) {
            throw ValidationException::withMessages(['filing_reference' => 'The filing reference may not exceed '.self::MAX_STRING.' characters.']);
        }

        $this->rateLimiter->consume($actor);

        return DB::transaction(function () use ($actor, $cycleId, $body, $filingReference, $shareWithClient): CycleNote {
            $cycle = ServiceCycle::query()->lockForUpdate()->findOrFail($cycleId);
            $this->assertStatus($cycle, [CycleStatus::Open, CycleStatus::ClosureRequested]);

            $note = new CycleNote;
            $note->forceFill([
                'cycle_id' => $cycleId,
                'author_id' => $actor->getAuthIdentifier(),
                'body' => $body,
                'filing_reference' => $filingReference,
                'share_with_client' => $shareWithClient,
                'created_at' => $this->clock->now(),
            ])->save();

            $this->audit->record($actor, $note, 'created', null, ['cycle_id' => $cycleId, 'share_with_client' => $shareWithClient]);

            return $note->refresh();
        }, 3);
    }

    /** @param list<array<string, mixed>> $items Each item carries document_type and label; validated here. */
    public function requestDocuments(Authenticatable $actor, int $cycleId, array $items): void
    {
        $this->authorizeCycle($actor, $cycleId);

        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'Select at least one document.']);
        }

        $types = $this->documents->types();
        $clean = [];

        foreach ($items as $i => $item) {
            $type = is_string($item['document_type'] ?? null) ? $item['document_type'] : '';
            $label = trim(is_string($item['label'] ?? null) ? $item['label'] : '');

            if (! array_key_exists($type, $types)) {
                throw ValidationException::withMessages(["items.$i.document_type" => 'Unknown document type.']);
            }

            if ($label === '' || mb_strlen($label) > self::MAX_STRING) {
                throw ValidationException::withMessages(["items.$i.label" => 'A label of up to '.self::MAX_STRING.' characters is required.']);
            }

            $clean[] = ['document_type' => $type, 'label' => $label];
        }

        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $cycleId, $clean): void {
            $cycle = ServiceCycle::query()->lockForUpdate()->findOrFail($cycleId);
            $this->assertStatus($cycle, [CycleStatus::Open]);

            $ids = [];

            foreach ($clean as $item) {
                $request = new DocumentRequest;
                $request->forceFill([
                    'cycle_id' => $cycleId,
                    'document_type' => $item['document_type'],
                    'label' => $item['label'],
                    'status' => DocumentRequestStatus::Requested,
                    'requested_at' => $this->clock->now(),
                ])->save();

                $this->audit->record($actor, $request, 'requested', null, ['cycle_id' => $cycleId, 'document_type' => $item['document_type']]);
                $ids[] = (int) $request->getKey();
            }

            event(new DocumentsRequested($cycleId, $ids));
        }, 3);
    }

    public function receiveDocument(Authenticatable $actor, int $requestId, UploadedFile $file, ?CarbonImmutable $expiresOn): DocumentRequest
    {
        $request = DocumentRequest::query()->findOrFail($requestId);
        $cycle = $request->cycle()->firstOrFail();
        $service = $cycle->service()->firstOrFail();
        $this->access->authorizeWork($actor, $service);

        $this->assertStatus($cycle, [CycleStatus::Open]);
        $this->assertRequested($request);
        $this->rateLimiter->consume($actor);

        // The external store runs before the transaction so its side effect is never held inside a DB lock.
        $reference = $this->documents->store($service->client()->firstOrFail(), (string) $request->getAttribute('document_type'), $file, $expiresOn, $actor);

        return DB::transaction(function () use ($actor, $requestId, $reference): DocumentRequest {
            $request = DocumentRequest::query()->lockForUpdate()->findOrFail($requestId);
            $this->assertStatus($request->cycle()->lockForUpdate()->firstOrFail(), [CycleStatus::Open]);
            $this->assertRequested($request);

            $request->forceFill([
                'status' => DocumentRequestStatus::Received,
                'received_at' => $this->clock->now(),
                'host_document_reference' => $reference,
            ])->save();

            $this->audit->record($actor, $request, 'received', null, ['document_type' => (string) $request->getAttribute('document_type')]);

            return $request->refresh();
        }, 3);
    }

    public function waiveDocument(Authenticatable $actor, int $requestId, string $reason): void
    {
        $request = DocumentRequest::query()->findOrFail($requestId);
        $this->access->authorizeWork($actor, $request->cycle()->firstOrFail()->service()->firstOrFail());

        $reason = trim($reason);

        if (mb_strlen($reason) < self::MIN_REASON) {
            throw ValidationException::withMessages(['reason' => 'Give a reason of at least '.self::MIN_REASON.' characters.']);
        }

        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $requestId, $reason): void {
            $request = DocumentRequest::query()->lockForUpdate()->findOrFail($requestId);
            $this->assertStatus($request->cycle()->lockForUpdate()->firstOrFail(), [CycleStatus::Open]);
            $this->assertRequested($request);

            $request->forceFill(['status' => DocumentRequestStatus::Waived])->save();
            $this->audit->record($actor, $request, 'waived', $reason);
        }, 3);
    }

    public function uploadFile(Authenticatable $actor, int $cycleId, DeliverableKind $kind, string $label, UploadedFile $file): CycleDeliverable
    {
        $cycle = $this->authorizeCycle($actor, $cycleId);

        $label = trim($label);

        if ($label === '' || mb_strlen($label) > self::MAX_STRING) {
            throw ValidationException::withMessages(['label' => 'A label of up to '.self::MAX_STRING.' characters is required.']);
        }

        $this->assertStatus($cycle, [CycleStatus::Open]);
        $this->rateLimiter->consume($actor);

        // Published before the transaction: an external write cannot be rolled back, so a failed
        // DB write below can orphan the file, but a DB lock is never held across the external call.
        $reference = $this->publisher->publish(
            $cycle->service()->firstOrFail()->client()->firstOrFail(),
            $file,
            $label,
            $kind !== DeliverableKind::WorkingFile,
            $actor,
        );

        return DB::transaction(function () use ($actor, $cycleId, $kind, $label, $reference): CycleDeliverable {
            $this->assertStatus(ServiceCycle::query()->lockForUpdate()->findOrFail($cycleId), [CycleStatus::Open]);

            $row = new CycleDeliverable;
            $row->forceFill([
                'cycle_id' => $cycleId,
                'kind' => $kind,
                'label' => $label,
                'host_reference' => $reference,
                'uploaded_by' => $actor->getAuthIdentifier(),
                'created_at' => $this->clock->now(),
            ])->save();

            $this->audit->record($actor, $row, 'uploaded', null, ['cycle_id' => $cycleId, 'kind' => $kind->value]);

            match ($kind) {
                DeliverableKind::Draft => event(new DraftPublished((int) $row->getKey())),
                DeliverableKind::Deliverable => event(new DeliverablePublished((int) $row->getKey())),
                DeliverableKind::WorkingFile => null,
            };

            return $row->refresh();
        }, 3);
    }

    private function authorizeCycle(Authenticatable $actor, int $cycleId): ServiceCycle
    {
        $cycle = ServiceCycle::query()->findOrFail($cycleId);
        $this->access->authorizeWork($actor, $cycle->service()->firstOrFail());

        return $cycle;
    }

    /** @param list<CycleStatus> $allowed */
    private function assertStatus(ServiceCycle $cycle, array $allowed): void
    {
        if (! in_array($cycle->getAttribute('status'), $allowed, true)) {
            throw new DomainException('cycle_not_open');
        }
    }

    private function assertRequested(DocumentRequest $request): void
    {
        if ($request->getAttribute('status') !== DocumentRequestStatus::Requested) {
            throw new DomainException('document_request_not_open');
        }
    }
}
