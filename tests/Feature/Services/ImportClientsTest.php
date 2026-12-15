<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Mebron\Timesheet\Contracts\Services\ClientDirectory;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Tests\RecordsFixture;

final class FakeImportDirectory implements ClientDirectory
{
    public function __construct(private readonly int $contactUserId) {}

    public function search(string $term, int $limit = 50): array
    {
        return [];
    }

    public function all(): iterable
    {
        yield 'k1';
        yield 'k2';
        yield 'k3';
    }

    public function resolve(string|int $hostKey, Authenticatable $actor): Client
    {
        $client = Client::query()->where('host_key', (string) $hostKey)->first() ?? (new Client)->forceFill(['host_key' => (string) $hostKey, 'name' => 'Host '.$hostKey, 'code' => 'H-'.$hostKey, 'type' => 'external']);
        $client->save();
        DB::table('timesheet_client_contacts')->updateOrInsert(['client_id' => $client->getKey()], ['user_id' => $this->contactUserId]);

        return $client;
    }
}

function withImportFixture(Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $manager = $fixture->employee();
        $other = $fixture->employee();
        Gate::define('timesheet.services.manage', fn ($actor) => $actor->is($manager));
        app()->instance(ClientDirectory::class, new FakeImportDirectory($other->getKey()));
        $test($manager, $other);
    } finally {
        $fixture->down();
    }
}

it('imports every directory client with host key and contact, idempotently', function (): void {
    withImportFixture(function ($manager): void {
        $this->artisan('timesheet:services:import-clients', ['--actor' => $manager->getKey()])
            ->expectsOutput('Imported 3 client(s): 3 created, 0 updated.')
            ->assertExitCode(0);

        expect(Client::query()->whereNotNull('host_key')->count())->toBe(3)
            ->and(DB::table('timesheet_client_contacts')->count())->toBe(3);

        $this->artisan('timesheet:services:import-clients', ['--actor' => $manager->getKey()])
            ->expectsOutput('Imported 3 client(s): 0 created, 3 updated.')
            ->assertExitCode(0);

        expect(Client::query()->whereNotNull('host_key')->count())->toBe(3);
    });
});

it('requires an actor', function (): void {
    withImportFixture(function (): void {
        $this->artisan('timesheet:services:import-clients')->assertExitCode(1);

        expect(Client::query()->whereNotNull('host_key')->count())->toBe(0);
    });
});

it('rejects an actor who cannot manage services or does not exist', function (): void {
    withImportFixture(function ($manager, $other): void {
        $this->artisan('timesheet:services:import-clients', ['--actor' => $other->getKey()])->assertExitCode(1);
        $this->artisan('timesheet:services:import-clients', ['--actor' => 99999])->assertExitCode(1);

        expect(Client::query()->whereNotNull('host_key')->count())->toBe(0);
    });
});
