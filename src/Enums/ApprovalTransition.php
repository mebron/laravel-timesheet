<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums;

enum ApprovalTransition: string
{
    case Submit = 'submitted';
    case Approve = 'approved';
    case Return = 'returned';
    case Reopen = 'reopened';

    public function capability(): Capability
    {
        return match ($this) {
            self::Submit => Capability::Record,
            self::Approve, self::Return => Capability::Approve,
            self::Reopen => Capability::Reopen,
        };
    }

    public function accepts(EntryStatus $status): bool
    {
        return match ($this) {
            self::Submit => $status === EntryStatus::Draft || $status === EntryStatus::Returned,
            self::Approve, self::Return => $status === EntryStatus::Submitted,
            self::Reopen => $status === EntryStatus::Approved,
        };
    }
}
