<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Tests\Fixtures\Models\HostEmployee;
use RuntimeException;

final class RecordsFixture
{
    public function up(): void
    {
        config()->set('timesheet.user_model', HostEmployee::class);

        Schema::create('fixture_employees', function (Blueprint $table): void {
            $table->bigIncrements('employee_number');
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        if (Artisan::call('migrate') !== 0) {
            throw new RuntimeException(Artisan::output());
        }
    }

    public function down(): void
    {
        if (Artisan::call('migrate:rollback') !== 0) {
            throw new RuntimeException(Artisan::output());
        }

        Schema::drop('notifications');
        Schema::drop('fixture_employees');
    }

    public function employee(): HostEmployee
    {
        $employee = new HostEmployee;
        $employee->save();

        return $employee;
    }

    public function task(string $code = 'GENERAL'): Task
    {
        $project = new Project;
        $project->forceFill(['name' => 'Synthetic project', 'code' => $code]);
        Client::query()->where('code', Client::INTERNAL_CODE)->firstOrFail()->projects()->save($project);

        $task = new Task;
        $task->forceFill(['name' => 'Synthetic task', 'code' => 'TASK']);
        $project->tasks()->save($task);

        return $task;
    }
}
