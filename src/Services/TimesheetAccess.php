<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Support\HostUser;

final readonly class TimesheetAccess
{
    public function __construct(
        private Gate $gate,
        private Repository $config,
        private HostUser $host,
    ) {}

    public function allows(Authenticatable $actor, Capability $capability): bool
    {
        try {
            $model = $this->host->model();
        } catch (InvalidArgumentException) {
            return false;
        }

        if (! $actor instanceof Model || ! $actor instanceof ($model::class) || ! $actor->exists || $actor->getKey() === null
            || $actor->getConnection() !== $model->getConnection()
            || $actor->getAuthIdentifier() !== $actor->getKey()) {
            return false;
        }

        $ability = $this->config->get('timesheet.permissions.'.$capability->value);

        if (! is_string($ability) || $ability === '') {
            return false;
        }

        return match ($this->config->get('timesheet.permission_driver', 'gate')) {
            'gate' => $this->gate->has($ability) && $this->gate->forUser($actor)->allows($ability),
            'spatie' => method_exists($actor, 'checkPermissionTo') && $actor->checkPermissionTo($ability) === true,
            default => false,
        };
    }

    public function mayRecord(Authenticatable $actor, Task $task): bool
    {
        if (! $this->allows($actor, Capability::Record) || $task->getAttribute('archived_at') !== null) {
            return false;
        }

        $project = $task->project()->first();
        $client = $project?->client()->first();

        return $project !== null && $client !== null
            && $project->getAttribute('archived_at') === null
            && $client->getAttribute('archived_at') === null
            && $project->users()->whereKey($actor->getAuthIdentifier())->exists()
            && $task->users()->whereKey($actor->getAuthIdentifier())->exists();
    }

    public function mayReview(Authenticatable $actor, Capability $capability, Task $task): bool
    {
        return $this->allows($actor, $capability) && (
            $this->allows($actor, Capability::Manage)
            || $task->project()->first()?->users()->whereKey($actor->getAuthIdentifier())->exists() === true
        );
    }

    /** @return Builder<TimeEntry> */
    public function reviewEntries(Authenticatable $actor, Capability $capability): Builder
    {
        if (! $this->allows($actor, $capability)) {
            throw new AuthorizationException;
        }

        $query = TimeEntry::query();

        if (! $this->allows($actor, Capability::Manage)) {
            $query->whereHas('task.project.users', fn (Builder $members) => $members->whereKey($actor->getAuthIdentifier()));
        }

        return $query;
    }
}
