<?php

declare(strict_types=1);

use Filament\Contracts\Plugin;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Mebron\Timesheet\TimesheetServiceProvider;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

if (interface_exists(Plugin::class) || class_exists(Livewire\Livewire::class)
    || $app->getProvider(TimesheetServiceProvider::class) === null
    || $app['config']->get('timesheet.timezone') !== 'Europe/London'
    || $app['config']->get('timesheet.features.timer') !== false
    || $app['config']->get('timesheet.features.manual') !== true) {
    throw new RuntimeException('Core discovery or merged configuration smoke check failed.');
}

if ($app->configurationIsCached()) {
    echo "Core booted from cached configuration without Filament or Livewire.\n";

    exit($kernel->call('config:clear'));
}

$published = $app->configPath('timesheet.php');
$original = file_get_contents($published);
if ($kernel->call('timesheet:install') !== 0 || $kernel->call('timesheet:install') !== 0
    || file_get_contents($published) !== $original) {
    throw new RuntimeException('The timesheet installer failed or changed the host configuration.');
}

$app['config']->set([
    'timesheet.user_model' => User::class,
    'database.default' => 'sqlite',
    'database.connections.sqlite.url' => null,
    'database.connections.sqlite.database' => ':memory:',
]);
$schema = $app['db']->connection()->getSchemaBuilder();
$schema->create('users', fn (Blueprint $table) => $table->id());
if ($kernel->call('migrate', ['--force' => true]) !== 0
    || $kernel->call('migrate', ['--force' => true]) !== 0 || ! $schema->hasTable('timesheet_entries')) {
    throw new RuntimeException('The core host migration smoke check failed.');
}

if ($kernel->call('config:cache') !== 0) {
    throw new RuntimeException($kernel->output());
}
