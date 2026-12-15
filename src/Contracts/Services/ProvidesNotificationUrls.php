<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Contracts\Services;

/**
 * Optional for a DeliverablePublisher: a link that stays usable inside a notification or email,
 * which may be opened days later. Without it, notifications use url().
 */
interface ProvidesNotificationUrls
{
    public function notificationUrl(string $reference): ?string;
}
