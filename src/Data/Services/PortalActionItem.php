<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Data\Services;

use Carbon\CarbonImmutable;

final readonly class PortalActionItem
{
    public const DOCUMENTS_REQUESTED = 'documents_requested';

    public const APPROVAL_PENDING = 'approval_pending';

    public const DOCUMENT_EXPIRING = 'document_expiring';

    /** @param self::* $kind */
    public function __construct(
        public string $kind,
        public string $label,
        public ?CarbonImmutable $dueDate,
        public string $serviceName,
    ) {}
}
