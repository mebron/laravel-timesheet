<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Models\Services\ClientDocument;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Services\ClientServices\Defaults\LocalDeliverablePublisher;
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

        $file = LocalDeliverablePublisher::resolve($id);
        abort_if($file === null, 404);
        abort_unless($this->mayOpen($actor, $file['client_id'], clientVisible: $file['visible']), 403);

        return $this->file($file['disk'], $file['path']);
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
            && DB::table('timesheet_client_contacts')->where('client_id', $clientId)->where('user_id', $key)->exists();
    }

    private function file(string $disk, string $path): Response
    {
        $storage = Storage::disk($disk);
        abort_unless($storage->exists($path), 404);

        return $storage->response($path);
    }
}
