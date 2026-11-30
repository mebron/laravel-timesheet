<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Models\RoleSettings;
use Mebron\Timesheet\Support\HostUser;

final readonly class RoleSettingsService
{
    public function __construct(
        private HostUser $host,
        private TimesheetAccess $access,
        private AuditLog $audit,
        private WriteRateLimiter $limiter,
    ) {}

    public function supportsRoles(): bool
    {
        return $this->roleModel() !== null;
    }

    public function current(bool $lock = false): RoleSettings
    {
        $query = RoleSettings::query();

        return ($lock ? $query->lockForUpdate() : $query)->findOrFail(1);
    }

    /** @return array<string, string> */
    public function options(string $search = '', ?string $selected = null): array
    {
        $model = $this->roleModel();

        if ($model === null) {
            return [];
        }

        $query = $model->newQuery()->where('guard_name', $this->guard());
        if ($selected !== null) {
            $query->where('name', $selected);
        } else {
            $query->whereLike('name', '%'.mb_substr(trim($search), 0, 128).'%')->orderBy('name')->limit(50);
        }

        $options = [];
        foreach ($query->pluck('name') as $name) {
            if (is_string($name)) {
                $options[$name] = $name;
            }
        }

        return $options;
    }

    public function save(Authenticatable $actor, ?string $staff, ?string $client): void
    {
        if (! $this->access->allows($actor, Capability::Manage)) {
            throw new AuthorizationException;
        }

        $this->limiter->consume($actor);

        DB::transaction(function () use ($actor, $staff, $client): void {
            $settings = $this->current(lock: true);
            $fields = ['staff_role' => $staff, 'client_role' => $client];

            foreach ($fields as $field => $role) {
                if ($role !== null && ! isset($this->options(selected: $role)[$role])) {
                    throw ValidationException::withMessages([$field => (string) __('timesheet::ui.invalid_role')]);
                }
            }

            $settings->forceFill($fields);
            if ($settings->isDirty()) {
                $settings->save();
                $this->audit->record($actor, $settings, 'role_filters_updated', metadata: $fields);
            }
        }, 3);
    }

    /** @return Builder<Model&Authenticatable> */
    public function users(bool $contact = false, bool $lockSettings = false): Builder
    {
        $query = $this->host->model()->newQuery();
        $role = $this->current($lockSettings)->getAttribute($contact ? 'client_role' : 'staff_role');

        if (! is_string($role)) {
            return $query;
        }

        if (! $this->supportsRoles()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('roles', function (Builder $roles) use ($role): void {
            $roles->where($roles->getModel()->qualifyColumn('name'), $role)
                ->where($roles->getModel()->qualifyColumn('guard_name'), $this->guard());
        });
    }

    private function roleModel(): ?Model
    {
        $user = $this->host->model();

        if (! method_exists($user, 'roles')) {
            return null;
        }

        $roles = $user->roles();

        $model = config('permission.models.role');
        $related = $roles instanceof BelongsToMany ? $roles->getRelated() : null;

        return is_string($model) && $related instanceof $model ? $related : null;
    }

    private function guard(): string
    {
        return (string) (config('timesheet.guard') ?? config('auth.defaults.guard'));
    }
}
