<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User;
use Illuminate\Notifications\Notifiable;

final class HostEmployee extends User
{
    use Notifiable;

    protected $table = 'fixture_employees';

    protected $primaryKey = 'employee_number';

    /** @return BelongsToMany<FixtureRole, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(FixtureRole::class, 'fixture_role_user', 'user_id', 'role_id');
    }
}
