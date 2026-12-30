<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services;

use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Enums\ClientType;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Models\TimerSession;
use Mebron\Timesheet\Support\HostUser;

final readonly class MasterDataService
{
    public function __construct(
        private TimesheetAccess $access,
        private HostUser $host,
        private AuditLog $audit,
        private WriteRateLimiter $rateLimiter,
        private RoleSettingsService $roleSettings,
    ) {}

    public function saveClient(Authenticatable $actor, ?int $id, string $name, string $code): Client
    {
        $this->authorize($actor);
        $this->rateLimiter->consume($actor);
        $data = $this->labels($name, $code);

        return DB::transaction(function () use ($actor, $id, $data): Client {
            $client = $id === null ? new Client : Client::query()->lockForUpdate()->findOrFail($id);

            if ($id === null) {
                $client->forceFill(['type' => ClientType::External]);
            }

            $client->forceFill($data)->save();
            $this->audit->record($actor, $client, $id === null ? 'created' : 'updated');

            return $client;
        }, 3);
    }

    public function setClientContact(Authenticatable $actor, int $clientId, ?int $userId): void
    {
        $this->authorize($actor);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $clientId, $userId): void {
            $client = Client::query()->lockForUpdate()->findOrFail($clientId);
            $contact = DB::table('timesheet_client_contacts')->where('client_id', $clientId);
            $previousId = $contact->value('user_id');
            $previous = $previousId === null ? null : (int) $previousId;
            if ($previous === $userId) {
                return;
            }

            if ($client->getAttribute('type') !== ClientType::External
                || ($userId !== null && ! $this->roleSettings->users(contact: true, lockSettings: true)->whereKey($userId)->exists())) {
                throw new DomainException('The selected client contact is not eligible.');
            }

            if ($userId === null) {
                $contact->delete();
            } else {
                $contact->upsert(['client_id' => $clientId, 'user_id' => $userId], ['client_id'], ['user_id']);
            }

            $this->audit->record($actor, $client, 'contact_updated', metadata: ['previous_user_id' => $previous, 'user_id' => $userId]);
        }, 3);
    }

    public function saveProject(Authenticatable $actor, ?int $id, int $clientId, string $name, string $code): Project
    {
        $this->authorize($actor);
        $this->rateLimiter->consume($actor);
        $data = $this->labels($name, $code);

        return DB::transaction(function () use ($actor, $id, $clientId, $data): Project {
            $project = $id === null ? new Project : Project::query()->lockForUpdate()->findOrFail($id);
            $client = Client::query()->lockForUpdate()->findOrFail($clientId);
            $this->requireActive($client);

            if ($id !== null && (int) $project->getAttribute('client_id') !== $clientId
                && (TimeEntry::query()->whereHas('task', fn ($task) => $task->where('project_id', $id))->exists()
                    || TimerSession::query()->whereHas('task', fn ($task) => $task->where('project_id', $id))->exists())) {
                throw new DomainException('A project with historical time or an open timer cannot change client.');
            }

            $project->forceFill($data + ['client_id' => $clientId])->save();
            $this->audit->record($actor, $project, $id === null ? 'created' : 'updated');

            return $project;
        }, 3);
    }

    public function saveTask(Authenticatable $actor, ?int $id, int $projectId, string $name, string $code): Task
    {
        $this->authorize($actor);
        $this->rateLimiter->consume($actor);
        $data = $this->labels($name, $code);

        return DB::transaction(function () use ($actor, $id, $projectId, $data): Task {
            $task = $id === null ? new Task : Task::query()->lockForUpdate()->findOrFail($id);
            $project = Project::query()->lockForUpdate()->findOrFail($projectId);
            $this->requireActive($project);
            $this->requireActive($project->client()->lockForUpdate()->firstOrFail());

            if ($id !== null && (int) $task->getAttribute('project_id') !== $projectId) {
                if (TimeEntry::query()->where('task_id', $id)->exists() || TimerSession::query()->where('task_id', $id)->exists()) {
                    throw new DomainException('A task with historical time or an open timer cannot change project.');
                }

                if (DB::table('timesheet_task_user')->where('task_id', $id)->whereNotIn(
                    'user_id', DB::table('timesheet_project_user')->select('user_id')->where('project_id', $projectId),
                )->exists()) {
                    throw new DomainException('Existing task members must belong to the destination project.');
                }
            }

            $task->forceFill($data + ['project_id' => $projectId])->save();
            $this->audit->record($actor, $task, $id === null ? 'created' : 'updated');

            return $task;
        }, 3);
    }

    /**
     * Creates a client service's project with its single "Service work" task and members.
     * Internal: the caller authorizes (services_manage) and owns the surrounding transaction.
     *
     * @param  list<int|string>  $memberIds
     */
    public function createServiceProject(Authenticatable $actor, Client $client, string $name, string $code, array $memberIds): Project
    {
        $data = $this->labels($name, $code);
        $memberIds = array_values(array_unique($memberIds));

        return DB::transaction(function () use ($actor, $client, $data, $memberIds): Project {
            $client = Client::query()->whereKey($client->getKey())->lockForUpdate()->firstOrFail();
            $this->requireActive($client);
            $this->validateNewStaff($memberIds, []);

            $project = new Project;
            $project->forceFill($data + ['client_id' => $client->getKey()])->save();
            $this->audit->record($actor, $project, 'created');

            $task = new Task;
            $task->forceFill(['name' => 'Service work', 'code' => 'WORK', 'project_id' => $project->getKey()])->save();
            $this->audit->record($actor, $task, 'created');

            $project->users()->sync($memberIds);
            $task->users()->sync($memberIds);
            $this->audit->record($actor, $project, 'members_updated', metadata: ['member_count' => count($memberIds)]);
            $this->audit->record($actor, $task, 'members_updated', metadata: ['member_count' => count($memberIds)]);

            return $project;
        }, 3);
    }

    /**
     * Replaces a service project's members on the project and all its tasks.
     * Internal: the caller authorizes (services_manage) and owns the surrounding transaction.
     *
     * @param  list<int|string>  $memberIds
     */
    public function syncServiceMembers(Authenticatable $actor, Project $project, array $memberIds): void
    {
        $memberIds = array_values(array_unique($memberIds));

        DB::transaction(function () use ($actor, $project, $memberIds): void {
            $project = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            $current = DB::table('timesheet_project_user')->where('project_id', $project->getKey())->pluck('user_id')->all();
            $this->validateNewStaff($memberIds, $current);

            $project->users()->sync($memberIds);
            $this->audit->record($actor, $project, 'members_updated', metadata: ['member_count' => count($memberIds)]);

            foreach (Task::query()->where('project_id', $project->getKey())->lockForUpdate()->get() as $task) {
                $task->users()->sync($memberIds);
                $this->audit->record($actor, $task, 'members_updated', metadata: ['member_count' => count($memberIds)]);
            }
        }, 3);
    }

    /** Internal: the caller authorizes (services_manage) and owns the surrounding transaction. */
    public function archiveServiceProject(Authenticatable $actor, Project $project): void
    {
        DB::transaction(function () use ($actor, $project): void {
            $locked = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->getAttribute('archived_at') === null) {
                $locked->forceFill(['archived_at' => now('UTC')])->save();
                $this->audit->record($actor, $locked, 'archived');
            }
        }, 3);
    }

    /**
     * Deletes a service project and its tasks, only while no time was ever logged against them.
     * Internal: the caller authorizes (services_manage) and owns the surrounding transaction.
     */
    public function deleteServiceProject(Authenticatable $actor, Project $project): void
    {
        DB::transaction(function () use ($actor, $project): void {
            $project = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
            $taskIds = Task::query()->where('project_id', $project->getKey())->lockForUpdate()->pluck('id')->all();

            if (TimeEntry::query()->whereIn('task_id', $taskIds)->exists() || TimerSession::query()->whereIn('task_id', $taskIds)->exists()) {
                throw new DomainException('project_has_time');
            }

            DB::table('timesheet_task_user')->whereIn('task_id', $taskIds)->delete();
            DB::table('timesheet_project_user')->where('project_id', $project->getKey())->delete();

            foreach (Task::query()->whereIn('id', $taskIds)->get() as $task) {
                $task->delete();
                $this->audit->record($actor, $task, 'deleted');
            }

            $project->delete();
            $this->audit->record($actor, $project, 'deleted');
        }, 3);
    }

    public function archive(Authenticatable $actor, Client|Project|Task $record): void
    {
        $this->authorize($actor);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $record): void {
            $locked = $record->newQuery()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->getAttribute('archived_at') === null) {
                $locked->forceFill(['archived_at' => now('UTC')])->save();
                $this->audit->record($actor, $locked, 'archived');
            }
        }, 3);
    }

    /** Makes an archived record available for new time again. Archived records inside it stay archived. */
    public function unarchive(Authenticatable $actor, Client|Project|Task $record): void
    {
        $this->authorize($actor);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $record): void {
            $locked = $record->newQuery()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->getAttribute('archived_at') === null) {
                return;
            }

            if ($locked instanceof Project && ClientService::query()->where('project_id', $locked->getKey())
                ->where('status', ServiceStatus::Discontinued->value)->exists()) {
                throw new DomainException('service_discontinued');
            }

            $locked->forceFill(['archived_at' => null])->save();
            $this->audit->record($actor, $locked, 'unarchived');
        }, 3);
    }

    /** @param list<int> $ids */
    public function setProjectMembers(Authenticatable $actor, int $projectId, array $ids): void
    {
        $this->authorize($actor);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $projectId, $ids): void {
            $project = Project::query()->lockForUpdate()->findOrFail($projectId);

            if ($this->host->model()->newQuery()->whereKey($ids)->count() !== count(array_unique($ids))) {
                throw new DomainException('Every member must be an existing host user.');
            }

            $this->validateNewStaff($ids, DB::table('timesheet_project_user')->where('project_id', $projectId)->pluck('user_id')->all());
            $project->users()->sync($ids);
            DB::table('timesheet_task_user')->whereIn(
                'task_id', Task::query()->select('id')->where('project_id', $projectId),
            )->whereNotIn('user_id', $ids)->delete();
            $this->audit->record($actor, $project, 'members_updated', metadata: ['member_count' => count(array_unique($ids))]);
        }, 3);
    }

    /** @param list<int> $ids */
    public function setTaskMembers(Authenticatable $actor, int $projectId, int $taskId, array $ids): void
    {
        $this->authorize($actor);
        $this->rateLimiter->consume($actor);

        DB::transaction(function () use ($actor, $projectId, $taskId, $ids): void {
            $task = Task::query()->where('project_id', $projectId)->lockForUpdate()->findOrFail($taskId);
            $project = $task->project()->lockForUpdate()->firstOrFail();

            if ($project->users()->whereKey($ids)->count() !== count(array_unique($ids))) {
                throw new DomainException('Every task member must belong to its project.');
            }

            $this->validateNewStaff($ids, DB::table('timesheet_task_user')->where('task_id', $taskId)->pluck('user_id')->all());
            $task->users()->sync($ids);
            $this->audit->record($actor, $task, 'members_updated', metadata: ['member_count' => count(array_unique($ids))]);
        }, 3);
    }

    /** @param list<int|string> $ids
     * @param  array<array-key, mixed>  $currentIds
     */
    private function validateNewStaff(array $ids, array $currentIds): void
    {
        $new = array_values(array_diff(array_unique($ids), $currentIds));
        if ($new !== [] && $this->roleSettings->users(lockSettings: true)->whereKey($new)->count() !== count($new)) {
            throw new DomainException('New staff must match the configured staff role.');
        }
    }

    private function authorize(Authenticatable $actor): void
    {
        if (! $this->access->allows($actor, Capability::Manage)) {
            throw new AuthorizationException;
        }
    }

    /** @return array{name: string, code: string} */
    private function labels(string $name, string $code): array
    {
        $name = trim($name);
        $code = strtoupper(trim($code));

        Validator::make(['name' => $name, 'code' => $code], [
            'name' => ['required', 'max:255'],
            'code' => ['required', 'max:64', 'regex:/\\A[A-Z0-9][A-Z0-9_-]*\\z/'],
        ])->validate();

        return ['name' => $name, 'code' => $code];
    }

    private function requireActive(Client|Project $record): void
    {
        if ($record->getAttribute('archived_at') !== null) {
            throw new DomainException('The destination is archived.');
        }
    }
}
