<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\ServiceProvider;
use Mebron\Timesheet\TimesheetServiceProvider;

it('registers package resources and default configuration', function (): void {
    $root = dirname(__DIR__, 2);

    expect(config('timesheet.timezone'))->toBe('UTC')
        ->and(config('timesheet.permissions.record'))->toBe('timesheet.record')
        ->and(array_map(realpath(...), app('view')->getFinder()->getHints()['timesheet']))->toContain(realpath($root.'/resources/views'))
        ->and(realpath(app('translator')->getLoader()->namespaces()['timesheet']))->toBe(realpath($root.'/lang'))
        ->and(array_map(realpath(...), app(Migrator::class)->paths()))->toContain(realpath($root.'/database/migrations'))
        ->and(array_values(ServiceProvider::pathsToPublish(TimesheetServiceProvider::class, 'timesheet-config')))
        ->toBe([config_path('timesheet.php')]);
});

it('rejects invalid configuration without echoing the supplied value', function (string $key, mixed $value): void {
    config()->set('timesheet.'.$key, $value);

    expect(fn () => app()->getProvider(TimesheetServiceProvider::class)->boot(config(), app(Gate::class)))
        ->toThrow(InvalidArgumentException::class, 'Invalid timesheet configuration [timesheet.'.explode('.', $key)[0].'].');
})->with([
    'invalid timezone' => ['timezone', 'Imaginary/Timezone'],
    'unsupported key type' => ['user_key_type', 'uuid'],
    'invalid week start' => ['week_starts_on', 0],
    'blank guard' => ['guard', ' '],
    'unknown permission driver' => ['permission_driver', 'unknown'],
    'string toggle' => ['features.timer', 'false'],
    'unknown feature' => ['features.typo', true],
    'empty permission' => ['permissions.manage', ''],
    'unbounded export' => ['export_limits.max_rows', 0],
]);
