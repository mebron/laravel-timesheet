<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Models;

use Illuminate\Database\Eloquent\Model;

final class RoleSettings extends Model
{
    public $timestamps = false;

    protected $table = 'timesheet_role_settings';
}
