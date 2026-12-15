<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums\Services;

enum DelayReason: string
{
    case ClientDelay = 'client_delay';
    case MissingDocuments = 'missing_documents';
    case Workload = 'workload';
    case SystemIssue = 'system_issue';
    case Other = 'other';
}
