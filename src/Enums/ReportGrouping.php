<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums;

enum ReportGrouping: string
{
    case Client = 'client';
    case Employee = 'employee';
    case Project = 'project';
}
