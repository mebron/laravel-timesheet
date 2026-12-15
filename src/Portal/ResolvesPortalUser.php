<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Portal;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\DatabaseNotification;
use Mebron\Timesheet\Notifications\Services\ServiceReminder;

/** Portal components never take an identity from the client: it is always the signed-in user. */
trait ResolvesPortalUser
{
    private function portalUser(): Authenticatable
    {
        $user = auth()->user();

        abort_if($user === null, 403);

        return $user;
    }

    /** @return Builder<DatabaseNotification> */
    private function ownNotifications(): Builder
    {
        $user = $this->portalUser();

        abort_unless($user instanceof Model, 403);

        return DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->getKey())
            ->where('data->module', ServiceReminder::MODULE);
    }
}
