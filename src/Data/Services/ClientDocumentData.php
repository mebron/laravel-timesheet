<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Data\Services;

use Carbon\CarbonImmutable;

final readonly class ClientDocumentData
{
    public function __construct(
        public string $reference,
        public string $type,
        public string $label,
        public ?CarbonImmutable $expiresOn,
        public ?string $url,
    ) {}

    public function isValidOn(CarbonImmutable $date): bool
    {
        return $this->expiresOn === null || $this->expiresOn->startOfDay()->greaterThanOrEqualTo($date->startOfDay());
    }
}
