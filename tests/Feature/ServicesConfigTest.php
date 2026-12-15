<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Foundation\Auth\User;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Support\HostUser;
use Mebron\Timesheet\TimesheetServiceProvider;

function bootTimesheetProvider(): void
{
    app()->getProvider(TimesheetServiceProvider::class)->boot(config(), app(Gate::class));
}

it('accepts the default services configuration', function (): void {
    bootTimesheetProvider();

    expect(config('timesheet.services.snooze_max_days'))->toBe(2)
        ->and(config('timesheet.services.notification_link_ttl_minutes'))->toBe(10080)
        ->and(config('timesheet.services.reminders.due_approaching'))->toBe([15, 7, 2])
        ->and(config('timesheet.features.services'))->toBeTrue()
        ->and(config('timesheet.permissions.services_manage'))->toBeString()
        ->and(Capability::ServicesReports->value)->toBe('services_reports');
});

it('rejects an invalid services configuration', function (string $key, mixed $value): void {
    config()->set('timesheet.services.'.$key, $value);

    expect(fn () => bootTimesheetProvider())
        ->toThrow(InvalidArgumentException::class, '[timesheet.services]');
})->with([
    'zero snooze' => ['snooze_max_days', 0],
    'excess snooze' => ['snooze_max_days', 3],
    'empty disk' => ['storage_disk', ''],
    'zero link ttl' => ['notification_link_ttl_minutes', 0],
    'negative reminder' => ['reminders.due_approaching', [15, -1]],
    'string toggle' => ['reminders.document_expiry_enabled', 'yes'],
    'unknown key' => ['typo', 1],
]);

it('rejects unknown binding classes', function (): void {
    config()->set('timesheet.services.bindings.document_store', 'Nope\\Missing');

    expect(fn () => bootTimesheetProvider())
        ->toThrow(InvalidArgumentException::class, '[timesheet.services]');
});

it('labels host users by name then email then key', function (): void {
    $user = new User;
    $user->forceFill(['id' => 7]);
    expect(HostUser::label($user))->toBe('#7');

    $user->forceFill(['email' => 'a@example.test']);
    expect(HostUser::label($user))->toBe('a@example.test');

    $user->forceFill(['name' => 'Ada']);
    expect(HostUser::label($user))->toBe('Ada');
});
