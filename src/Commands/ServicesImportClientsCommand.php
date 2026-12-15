<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Mebron\Timesheet\Contracts\Services\ClientDirectory;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Services\ClientServices\ServiceAccess;
use Mebron\Timesheet\Support\HostUser;

final class ServicesImportClientsCommand extends Command
{
    protected $signature = 'timesheet:services:import-clients {--actor= : Id of the host user (with services_manage) performing the import}';

    protected $description = 'Import every client from the configured client directory (safe to run more than once)';

    public function handle(ClientDirectory $directory, HostUser $users, ServiceAccess $access): int
    {
        $actorId = (string) $this->option('actor');

        if ($actorId === '' || ! ctype_digit($actorId)) {
            $this->error('The --actor option (a host user id) is required.');

            return self::FAILURE;
        }

        $actor = $users->model()->newQuery()->find((int) $actorId);

        if (! $actor instanceof Authenticatable) {
            $this->error("User {$actorId} was not found.");

            return self::FAILURE;
        }

        if (! $access->canManage($actor)) {
            $this->error("User {$actorId} is not allowed to manage client services.");

            return self::FAILURE;
        }

        $created = 0;
        $updated = 0;

        foreach ($directory->all() as $hostKey) {
            $existed = Client::query()->where('host_key', (string) $hostKey)->exists();
            $directory->resolve($hostKey, $actor);
            $existed ? $updated++ : $created++;
        }

        $this->line('Imported '.($created + $updated)." client(s): {$created} created, {$updated} updated.");

        return self::SUCCESS;
    }
}
