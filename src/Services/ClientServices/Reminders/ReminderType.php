<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Services\ClientServices\Reminders;

enum ReminderType: string
{
    case DueApproaching = 'due_approaching';
    case DueMissed = 'due_missed';
    case StageStale = 'stage_stale';
    case ClientInfoPending = 'client_info_pending';
    case ServiceAssigned = 'service_assigned';
    case ClosureRequested = 'closure_requested';
    case ClientDocumentsRequested = 'client_documents_requested';
    case ClientDeadlineUpcoming = 'client_deadline_upcoming';
    case ClientApprovalPending = 'client_approval_pending';
    case ClientDocumentExpiring = 'client_document_expiring';
    case ClientFiled = 'client_filed';

    /** Only staff nudges may be snoozed; due/overdue alerts and client messages may not. */
    public function isSnoozable(): bool
    {
        return match ($this) {
            self::DueApproaching, self::StageStale, self::ClientInfoPending => true,
            default => false,
        };
    }
}
