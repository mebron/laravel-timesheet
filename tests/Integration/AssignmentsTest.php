<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Support\HostUser;
use Mebron\Timesheet\Tests\Fixtures\Models\HostEmployee;

it('resolves users from the selected Eloquent guard or explicit configuration', function (): void {
    config()->set('timesheet.guard', 'employees');
    config()->set('auth.guards.employees.provider', 'employees');
    config()->set('auth.providers.employees', ['driver' => 'eloquent', 'model' => HostEmployee::class]);

    $host = app(HostUser::class);

    expect($host->model())->toBeInstanceOf(HostEmployee::class);

    config()->set('timesheet.user_model', Project::class);
    expect($host->model(...))->toThrow(InvalidArgumentException::class);

    config()->set('timesheet.user_model', HostEmployee::class);
    config()->set('timesheet.guard', 'missing');
    expect($host->model())->toBeInstanceOf(HostEmployee::class);
});

it('rejects a non-integer physical primary key before creating pivots', function (): void {
    config()->set('timesheet.user_model', HostEmployee::class);

    Schema::create('fixture_employees', fn (Blueprint $table) => $table->string('employee_number')->primary());

    try {
        expect(app(HostUser::class)->foreignKeyDefinition(...))
            ->toThrow(InvalidArgumentException::class, 'The host database user key must be an integer column.');
    } finally {
        Schema::drop('fixture_employees');
    }
})->group('database');

it('stores separate unique memberships with restrictive host foreign keys', function (bool $bigKey): void {
    config()->set('timesheet.user_model', HostEmployee::class);

    Schema::create('fixture_employees', function (Blueprint $table) use ($bigKey): void {
        if ($bigKey) {
            $table->bigIncrements('employee_number');
        } else {
            $table->integer('employee_number', autoIncrement: true);
        }
        $table->timestamps();
    });

    $root = dirname(__DIR__, 2).'/database/migrations/';
    $options = [
        '--realpath' => true,
        '--path' => [
            $root.'2026_11_29_000001_create_timesheet_master_data.php',
            $root.'2026_11_29_000002_create_timesheet_assignments.php',
        ],
    ];

    try {
        expect(Artisan::call('migrate', $options))->toBe(0);
        $employee = new HostEmployee;
        $employee->save();
        $project = new Project;
        $project->forceFill(['code' => 'P', 'name' => 'Synthetic project']);
        Client::query()->where('code', Client::INTERNAL_CODE)->firstOrFail()->projects()->save($project);

        $task = new Task;
        $task->forceFill(['code' => 'T', 'name' => 'Synthetic task']);
        $project->tasks()->save($task);

        $project->users()->attach($employee);
        expect($project->users()->firstOrFail()->is($employee))->toBeTrue()
            ->and($task->users()->exists())->toBeFalse();

        $task->users()->attach($employee);
        expect($task->users()->firstOrFail()->is($employee))->toBeTrue()
            ->and(fn () => $project->users()->attach($employee))->toThrow(QueryException::class)
            ->and(fn () => $task->users()->attach($employee))->toThrow(QueryException::class)
            ->and(fn () => $task->users()->attach(99999))->toThrow(QueryException::class)
            ->and(fn () => $employee->delete())->toThrow(QueryException::class);
    } finally {
        expect(Artisan::call('migrate:rollback', $options))->toBe(0);
        Schema::drop('fixture_employees');
    }
})->with(['signed 32-bit' => false, 'unsigned 64-bit' => true])->group('database');
