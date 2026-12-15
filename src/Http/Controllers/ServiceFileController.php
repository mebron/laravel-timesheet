<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientDocument;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\PublishedFile;
use Mebron\Timesheet\Services\TimesheetAccess;
use Symfony\Component\HttpFoundation\Response;

final readonly class ServiceFileController
{
    public function __construct(private TimesheetAccess $access) {}

    public function __invoke(Request $request, string $kind, string $id): Response
    {
        $actor = $request->user();
        abort_unless($actor instanceof Authenticatable, 403);

        if ($kind === 'document') {
            $document = ctype_digit($id) ? ClientDocument::query()->find((int) $id) : null;
            abort_if($document === null, 404);

            $clientId = (int) $document->getAttribute('client_id');
            abort_unless($this->mayOpen($actor, $clientId, clientVisible: true), 403);

            return $this->file((string) $document->getAttribute('disk'), (string) $document->getAttribute('path'));
        }

        $published = ctype_digit($id) ? PublishedFile::query()->find((int) $id) : null;
        abort_if($published === null, 404);
        abort_unless($this->mayOpen($actor, (int) $published->getAttribute('client_id'), clientVisible: (bool) $published->getAttribute('visible_to_client')), 403);

        return $this->file((string) $published->getAttribute('disk'), (string) $published->getAttribute('path'));
    }

    private function mayOpen(Authenticatable $actor, int $clientId, bool $clientVisible): bool
    {
        if ($this->access->allows($actor, Capability::ServicesManage)) {
            return true;
        }

        $key = $actor->getAuthIdentifier();

        if (ClientService::query()->where('client_id', $clientId)
            ->where(fn ($query) => $query->where('assigned_user_id', $key)->orWhere('reviewer_user_id', $key))
            ->exists()) {
            return true;
        }

        return $clientVisible
            && Client::query()->find($clientId)?->contact()?->getAuthIdentifier() === $key;
    }

    private function file(string $disk, string $path): Response
    {
        $storage = Storage::disk($disk);
        abort_unless($storage->exists($path), 404);

        return $storage->download($path, basename($path), ['X-Content-Type-Options' => 'nosniff']);
    }
}
