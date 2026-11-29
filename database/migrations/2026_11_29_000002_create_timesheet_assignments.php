<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Mebron\Timesheet\Support\HostUser;

return new class extends Migration
{
    public function up(): void
    {
        $host = app(HostUser::class);
        $userKey = $host->foreignKeyDefinition();

        Schema::create('timesheet_project_user', function (Blueprint $table) use ($host, $userKey): void {
            $table->foreignId('project_id')->constrained('timesheet_projects', indexName: 'timesheet_project_user_project_fk')->restrictOnDelete();
            $table->index('user_id', 'timesheet_project_user_user_index');
            $host->addForeignKey($table, $userKey, 'user_id', 'timesheet_project_user_user_fk');
            $table->unique(['project_id', 'user_id'], 'timesheet_project_user_unique');
            $table->timestamps();
        });

        Schema::create('timesheet_task_user', function (Blueprint $table) use ($host, $userKey): void {
            $table->foreignId('task_id')->constrained('timesheet_tasks', indexName: 'timesheet_task_user_task_fk')->restrictOnDelete();
            $table->index('user_id', 'timesheet_task_user_user_index');
            $host->addForeignKey($table, $userKey, 'user_id', 'timesheet_task_user_user_fk');
            $table->unique(['task_id', 'user_id'], 'timesheet_task_user_unique');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('timesheet_task_user');
        Schema::dropIfExists('timesheet_project_user');
    }
};
