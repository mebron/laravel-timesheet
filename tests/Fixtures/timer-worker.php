<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Gate;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Services\TimerService;
use Mebron\Timesheet\Tests\Fixtures\Models\HostEmployee;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\TimesheetServiceProvider;
use Orchestra\Testbench\Foundation\Application;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if (getenv('TIMESHEET_TEST_DB') !== 'mysql' || getenv('DB_DATABASE') !== 'timesheet_test'
    || getenv('DB_HOST') !== '127.0.0.1' || ! getenv('DB_PORT')) {
    throw new RuntimeException('The concurrency worker requires the disposable loopback MySQL database.');
}

$app = Application::create();
$app->make(Kernel::class)->bootstrap();
$app->register(TimesheetServiceProvider::class);
config()->set([
    'timesheet.user_model' => HostEmployee::class,
    'cache.default' => 'array',
    'database.default' => 'mysql',
    'database.connections.mysql.url' => null,
    'database.connections.mysql.unix_socket' => null,
    'database.connections.mysql.host' => '127.0.0.1',
    'database.connections.mysql.port' => getenv('DB_PORT'),
    'database.connections.mysql.database' => 'timesheet_test',
    'database.connections.mysql.username' => getenv('DB_USERNAME'),
    'database.connections.mysql.password' => (string) getenv('DB_PASSWORD'),
]);
Gate::define('timesheet.record', fn () => true);
$app->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-01-01 08:00:00', 'UTC')));

$actor = HostEmployee::query()->findOrFail((int) $argv[2]);
$timer = app(TimerService::class);
echo "ready\n";
flush();

try {
    if ($argv[1] === 'start') {
        $timer->start($actor, (int) $argv[3]);
        echo "started\n";
    } elseif ($argv[1] === 'finalize') {
        $entry = $timer->finalize($actor, 'Synthetic activity', $argv[3])->sole();
        echo 'entry='.$entry->getKey()."\n";
    } else {
        throw new InvalidArgumentException('Unknown concurrency operation.');
    }
} catch (DomainException $exception) {
    if ($argv[1] !== 'start' || $exception->getMessage() !== __('timesheet::timer.conflict')) {
        throw $exception;
    }

    echo "conflict\n";
}
