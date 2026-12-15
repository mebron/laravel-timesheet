<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums\Services;

enum AwaitsClient: string
{
    case Information = 'information';
    case Approval = 'approval';
}
