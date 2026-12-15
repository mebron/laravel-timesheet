<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums\Services;

enum ServiceStatus: string
{
    case Active = 'active';
    case Discontinued = 'discontinued';
    case Completed = 'completed';
}
