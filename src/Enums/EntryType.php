<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums;

enum EntryType: string
{
    case Manual = 'manual';
    case Timer = 'timer';
}
