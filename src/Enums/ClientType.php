<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums;

enum ClientType: string
{
    case External = 'external';
    case Internal = 'internal';
}
