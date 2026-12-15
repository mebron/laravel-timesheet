<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums\Services;

enum DocumentRequestStatus: string
{
    case Requested = 'requested';
    case Received = 'received';
    case Waived = 'waived';
}
