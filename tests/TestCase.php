<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Tests;

use Livewire\LivewireServiceProvider;
use Mebron\Timesheet\TimesheetServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use RuntimeException;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [LivewireServiceProvider::class, TimesheetServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $driver = getenv('TIMESHEET_TEST_DB') ?: 'sqlite';
        $config = $app['config'];

        if ($driver === 'mysql') {
            if (getenv('DB_DATABASE') !== 'timesheet_test' || getenv('DB_HOST') !== '127.0.0.1' || ! getenv('DB_PORT')) {
                throw new RuntimeException('MySQL tests require an explicit loopback port and the disposable timesheet_test database.');
            }

            $config->set('database.connections.mysql.url', null);
            $config->set('database.connections.mysql.unix_socket', null);
        } elseif ($driver === 'sqlite') {
            $config->set('database.connections.sqlite.url', null);
            $config->set('database.connections.sqlite.database', ':memory:');
        } else {
            throw new RuntimeException('Unsupported test database driver.');
        }

        $config->set('database.default', $driver);
        $config->set('cache.default', 'array');
        $config->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }
}
