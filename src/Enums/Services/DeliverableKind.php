<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums\Services;

enum DeliverableKind: string
{
    case WorkingFile = 'working_file';
    case Draft = 'draft';
    case Deliverable = 'deliverable';
}
