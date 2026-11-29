<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Tests\Fixtures\Models;

use Illuminate\Foundation\Auth\User;

final class HostEmployee extends User
{
    protected $table = 'fixture_employees';

    protected $primaryKey = 'employee_number';
}
