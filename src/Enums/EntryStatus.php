<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums;

enum EntryStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Returned = 'returned';
}
