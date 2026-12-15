<?php

declare(strict_types=1);

namespace Mebron\Timesheet;

use DateTimeZone;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Mebron\Timesheet\Commands\InstallCommand;
use Mebron\Timesheet\Commands\ServicesDailyCommand;
use Mebron\Timesheet\Commands\ServicesImportClientsCommand;
use Mebron\Timesheet\Commands\ServicesRemindCommand;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Contracts\Services\ClientDirectory;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Contracts\Services\ServiceUrls;
use Mebron\Timesheet\Events\Services\ClosureRequested;
use Mebron\Timesheet\Events\Services\DeliverablePublished;
use Mebron\Timesheet\Events\Services\DocumentsRequested;
use Mebron\Timesheet\Events\Services\DraftPublished;
use Mebron\Timesheet\Events\Services\ServiceAssigned;
use Mebron\Timesheet\Listeners\Services\SendImmediateReminders;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Policies\TimeEntryPolicy;
use Mebron\Timesheet\Portal\ActionNeeded;
use Mebron\Timesheet\Portal\MyServices;
use Mebron\Timesheet\Portal\NotificationsBell;
use Mebron\Timesheet\Portal\NotificationsList;
use Mebron\Timesheet\Services\ClientServices\Defaults\LocalDeliverablePublisher;
use Mebron\Timesheet\Services\ClientServices\Defaults\LocalDocumentStore;
use Mebron\Timesheet\Services\ClientServices\Defaults\NullClientDirectory;
use Mebron\Timesheet\Services\ClientServices\Defaults\NullServiceUrls;
use Mebron\Timesheet\Support\SystemClock;

final class TimesheetServiceProvider extends ServiceProvider
{
    /** Test seam: null means detect Livewire with class_exists, a bool overrides the detection. */
    public static ?bool $livewireAvailable = null;

    public function register(): void
    {
        $this->replaceConfigRecursivelyFrom(__DIR__.'/../config/timesheet.php', 'timesheet');
        $this->app->singleton(Clock::class, SystemClock::class);

        // bindIf: the Filament plugin may already have bound a panel-aware resolver.
        $this->app->bindIf(ServiceUrls::class, NullServiceUrls::class);

        foreach ([
            'client_directory' => [ClientDirectory::class, NullClientDirectory::class],
            'document_store' => [DocumentStore::class, LocalDocumentStore::class],
            'deliverable_publisher' => [DeliverablePublisher::class, LocalDeliverablePublisher::class],
        ] as $name => [$contract, $default]) {
            $this->app->bind($contract, function ($app) use ($name, $default) {
                $class = $app['config']->get('timesheet.services.bindings.'.$name);

                return $app->make(is_string($class) ? $class : $default);
            });
        }
    }

    public function boot(Repository $config, Gate $gate): void
    {
        $this->validateConfiguration($config);
        $gate->policy(TimeEntry::class, TimeEntryPolicy::class);

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/services.php');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'timesheet');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'timesheet');

        Event::listen(
            [ServiceAssigned::class, ClosureRequested::class, DocumentsRequested::class, DraftPublished::class, DeliverablePublished::class],
            SendImmediateReminders::class,
        );

        $this->publishes([
            __DIR__.'/../config/timesheet.php' => config_path('timesheet.php'),
        ], 'timesheet-config');

        $this->publishes([
            __DIR__.'/../resources/views/portal' => resource_path('views/vendor/timesheet/portal'),
        ], 'timesheet-portal-views');

        $this->registerPortalComponents();

        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class, ServicesDailyCommand::class, ServicesImportClientsCommand::class, ServicesRemindCommand::class]);
        }
    }

    /** Registers the optional Livewire client portal. Core never references Livewire classes directly. */
    public function registerPortalComponents(): bool
    {
        $available = self::$livewireAvailable ?? class_exists('Livewire\\Livewire');

        if (! $available || ! config('timesheet.features.client_portal') || ! $this->app->bound('livewire')) {
            return false;
        }

        $livewire = $this->app->make('livewire');

        foreach ([
            'my-services' => MyServices::class,
            'action-needed' => ActionNeeded::class,
            'notifications-bell' => NotificationsBell::class,
            'notifications-list' => NotificationsList::class,
        ] as $name => $class) {
            $livewire->component('timesheet-services.'.$name, $class);
        }

        return true;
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
                'services' => $this->validServices($value),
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

    private function validServices(mixed $values): bool
    {
        if (! is_array($values) || ! $this->exactKeys($values, ['storage_disk', 'snooze_max_days', 'notification_link_ttl_minutes', 'document_types', 'bindings', 'reminders'])) {
            return false;
        }

        if (! $this->isPositiveInt($values['notification_link_ttl_minutes'])) {
            return false;
        }

        if (! $this->isIdentifier($values['storage_disk']) || ! is_int($values['snooze_max_days'])
            || $values['snooze_max_days'] < 1 || $values['snooze_max_days'] > 2) {
            return false;
        }

        $types = $values['document_types'];
        if (! is_array($types) || array_any(array_keys($types), fn ($key) => ! is_string($key) || $key === '')
            || array_any($types, fn ($label) => ! is_string($label) || $label === '')) {
            return false;
        }

        $bindings = $values['bindings'];
        if (! is_array($bindings) || ! $this->exactKeys($bindings, ['client_directory', 'document_store', 'deliverable_publisher'])) {
            return false;
        }

        foreach ($bindings as $class) {
            if ($class !== null && (! is_string($class) || (! class_exists($class) && ! interface_exists($class)))) {
                return false;
            }
        }

        $reminders = $values['reminders'];
        if (! is_array($reminders) || ! $this->exactKeys($reminders, [
            'due_approaching', 'due_missed_repeat_days', 'client_info_pending_every',
            'client_documents_requested_every', 'client_deadline_upcoming',
            'client_approval_pending_every', 'client_document_expiring', 'document_expiry_enabled',
        ])) {
            return false;
        }

        foreach ($reminders as $name => $value) {
            $valid = match ($name) {
                'due_approaching', 'client_deadline_upcoming', 'client_document_expiring' => is_array($value)
                    && $value !== [] && array_is_list($value) && array_all($value, $this->isPositiveInt(...)),
                'document_expiry_enabled' => is_bool($value),
                default => $this->isPositiveInt($value),
            };

            if (! $valid) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $keys
     */
    private function exactKeys(array $values, array $keys): bool
    {
        return array_diff_key($values, array_flip($keys)) === [] && array_diff_key(array_flip($keys), $values) === [];
    }

    private function isPositiveInt(mixed $value): bool
    {
        return is_int($value) && $value > 0;
    }

    private function isIdentifier(mixed $value): bool
    {
        return is_string($value) && $value !== '' && ! preg_match('/\s/', $value);
    }
}
