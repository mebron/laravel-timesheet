<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums\Services;

enum ServiceReport: string
{
    case ComplianceCalendar = 'compliance_calendar';
    case Delay = 'delay';
    case StaffWorkload = 'staff_workload';
    case ClientRegister = 'client_register';
    case DocumentExpiry = 'document_expiry';
    case OnTime = 'on_time';

    public function title(): string
    {
        return match ($this) {
            self::ComplianceCalendar => 'Compliance calendar',
            self::Delay => 'Delay report',
            self::StaffWorkload => 'Staff workload',
            self::ClientRegister => 'Client register',
            self::DocumentExpiry => 'Document expiry',
            self::OnTime => 'On-time filing',
        };
    }
}
