<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Services\RoleSettingsService;
use Mebron\Timesheet\Services\TimesheetAccess;
use Mebron\Timesheet\Support\HostUser;

final readonly class ServiceAccess
{
    public function __construct(
        private TimesheetAccess $access,
        private RoleSettingsService $roleSettings,
        private HostUser $host,
        private Repository $config,
    ) {}

    public function canManage(Authenticatable $actor): bool
    {
        return $this->access->allows($actor, Capability::ServicesManage);
    }

    public function canWork(Authenticatable $actor): bool
    {
        return $this->access->allows($actor, Capability::ServicesWork);
    }

    public function canReport(Authenticatable $actor): bool
    {
        return $this->access->allows($actor, Capability::ServicesReports);
    }

    public function authorizeManage(Authenticatable $actor): void
    {
        if (! $this->canManage($actor)) {
            throw new AuthorizationException;
        }
    }

    public function worksOn(Authenticatable $actor, ClientService $service): bool
    {
        if ($this->canManage($actor)) {
            return true;
        }

        return $this->canWork($actor) && (
            $this->sameKey($actor, $service->getAttribute('assigned_user_id'))
            || $this->sameKey($actor, $service->getAttribute('reviewer_user_id'))
        );
    }

    public function authorizeWork(Authenticatable $actor, ClientService $service): void
    {
        if (! $this->worksOn($actor, $service)) {
            throw new AuthorizationException;
        }
    }

    /** Whether the actor is assigned or reviewing any service of the client (or manages services). */
    public function worksOnClient(Authenticatable $actor, Client $client): bool
    {
        if ($this->canManage($actor)) {
            return true;
        }

        $key = $actor->getAuthIdentifier();

        return $this->canWork($actor) && ClientService::query()->where('client_id', $client->getKey())
            ->where(fn ($query) => $query->where('assigned_user_id', $key)->orWhere('reviewer_user_id', $key))
            ->exists();
    }

    public function isContactOf(Authenticatable $actor, Client $client): bool
    {
        $key = $actor->getAuthIdentifier();

        return $key !== null && DB::table('timesheet_client_contacts')
            ->where('client_id', $client->getKey())->where('user_id', $key)->exists();
    }

    /** @return Collection<int, Model&Authenticatable> */
    public function admins(): Collection
    {
        if ($this->config->get('timesheet.permission_driver', 'gate') === 'spatie') {
            $ability = $this->config->get('timesheet.permissions.'.Capability::ServicesManage->value);
            $model = $this->host->model();

            if (! is_string($ability) || ! method_exists($model, 'scopePermission')) {
                return new Collection;
            }

            return new Collection($model->newQuery()->scopes(['permission' => [$ability]])->get()->all());
        }

        return (new Collection($this->roleSettings->users()->get()->all()))
            ->filter(fn (Model $user): bool => $this->access->allows($user, Capability::ServicesManage))
            ->values();
    }

    private function sameKey(Authenticatable $actor, mixed $id): bool
    {
        return $id !== null && (string) $id === (string) $actor->getAuthIdentifier();
    }
}
