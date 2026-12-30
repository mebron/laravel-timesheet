<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Mebron\Timesheet\Data\Services\TemplateData;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Services\AuditLog;
use Mebron\Timesheet\Services\WriteRateLimiter;

final readonly class TemplateService
{
    public function __construct(
        private ServiceAccess $access,
        private AuditLog $audit,
        private WriteRateLimiter $rateLimiter,
    ) {}

    public function save(Authenticatable $actor, ?int $id, TemplateData $data): ServiceTemplate
    {
        $this->access->authorizeManage($actor);
        $this->rateLimiter->consume($actor);

        return DB::transaction(function () use ($actor, $id, $data): ServiceTemplate {
            $template = $id === null ? new ServiceTemplate : ServiceTemplate::query()->lockForUpdate()->findOrFail($id);
            $template->forceFill([
                'name' => $data->name,
                'code' => $data->code,
                'frequency' => $data->frequency,
                'description' => $data->description,
                'is_custom' => $data->isCustom,
                'due_rule' => $data->dueRule,
                'reminder_settings' => $data->reminderSettings,
            ])->save();

            $template->fields()->delete();
            $template->stages()->delete();
            $template->documents()->delete();

            foreach ($data->fields as $position => $field) {
                $template->fields()->forceCreate($field + ['position' => $position]);
            }

            foreach ($data->stages as $position => $stage) {
                $template->stages()->forceCreate($stage + ['position' => $position]);
            }

            foreach ($data->documents as $document) {
                $template->documents()->forceCreate($document);
            }

            $this->audit->record($actor, $template, $id === null ? 'created' : 'updated');

            return $template->refresh();
        }, 3);
    }

    public function archive(Authenticatable $actor, int $id): void
    {
        $this->access->authorizeManage($actor);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $id): void {
            $template = ServiceTemplate::query()->lockForUpdate()->findOrFail($id);

            if ($template->getAttribute('archived_at') === null) {
                $template->forceFill(['archived_at' => now('UTC')])->save();
                $this->audit->record($actor, $template, 'archived');
            }
        }, 3);
    }

    public function unarchive(Authenticatable $actor, int $id): void
    {
        $this->access->authorizeManage($actor);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $id): void {
            $template = ServiceTemplate::query()->lockForUpdate()->findOrFail($id);

            if ($template->getAttribute('archived_at') !== null) {
                $template->forceFill(['archived_at' => null])->save();
                $this->audit->record($actor, $template, 'unarchived');
            }
        }, 3);
    }
}
