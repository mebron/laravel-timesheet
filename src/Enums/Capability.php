<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums;

enum Capability: string
{
    case Record = 'record';
    case Manage = 'manage';
    case Approve = 'approve';
    case Reopen = 'reopen';
    case Reports = 'reports';
    case Export = 'export';
    case ServicesManage = 'services_manage';
    case ServicesWork = 'services_work';
    case ServicesReports = 'services_reports';
}
