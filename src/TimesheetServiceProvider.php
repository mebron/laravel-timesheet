<?php

declare(strict_types=1);

namespace Mebron\Timesheet;

use DateTimeZone;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Mebron\Timesheet\Commands\InstallCommand;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Policies\TimeEntryPolicy;
use Mebron\Timesheet\Support\SystemClock;

final class TimesheetServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->replaceConfigRecursivelyFrom(__DIR__.'/../config/timesheet.php', 'timesheet');
        $this->app->singleton(Clock::class, SystemClock::class);
    }

    public function boot(Repository $config, Gate $gate): void
    {
        $this->validateConfiguration($config);
        $gate->policy(TimeEntry::class, TimeEntryPolicy::class);

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'timesheet');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'timesheet');

        $this->publishes([
            __DIR__.'/../config/timesheet.php' => config_path('timesheet.php'),
        ], 'timesheet-config');

        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class]);
        }
    }

    private function validateConfiguration(Repository $config): void
    {
        $defaults = require __DIR__.'/../config/timesheet.php';

        foreach ($defaults as $key => $default) {
            $value = $config->get('timesheet.'.$key, $key === 'permission_driver' ? $default : null);

            $valid = match ($key) {
                'user_model', 'guard', 'panel_id' => $value === null || $this->isIdentifier($value),
                'user_key_type' => $value === 'integer',
                'permission_driver' => in_array($value, ['gate', 'spatie'], true),
                'timezone' => is_string($value) && in_array($value, DateTimeZone::listIdentifiers(), true),
                'week_starts_on' => is_int($value) && $value >= 1 && $value <= 7,
                default => is_array($default) && $this->validGroup($key, $default, $value),
            };

            if (! $valid) {
                throw new InvalidArgumentException("Invalid timesheet configuration [timesheet.{$key}].");
            }
        }
    }

    /** @param array<string, mixed> $defaults */
    private function validGroup(string $key, array $defaults, mixed $values): bool
    {
        if (! is_array($values) || array_diff_key($values, $defaults) !== []) {
            return false;
        }

        foreach ($defaults as $name => $default) {
            $value = $values[$name] ?? null;

            $valid = match ($key) {
                'features' => is_bool($value),
                'permissions' => $this->isIdentifier($value),
                'export_limits', 'write_limits' => is_int($value) && $value > 0,
                default => false,
            };

            if (! $valid) {
                return false;
            }
        }

        return true;
    }

    private function isIdentifier(mixed $value): bool
    {
        return is_string($value) && $value !== '' && ! preg_match('/\s/', $value);
    }
}
