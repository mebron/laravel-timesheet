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

        Schema::create('timesheet_entries', function (Blueprint $table) use ($host, $userKey): void {
            $table->id();
            $host->addForeignKey($table, $userKey, 'user_id', 'timesheet_entries_user_fk');
            $table->foreignId('task_id')->constrained('timesheet_tasks', indexName: 'timesheet_entries_task_fk')->restrictOnDelete();
            $table->date('work_date');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('stopped_at')->nullable();
            $table->unsignedInteger('duration_seconds');
            $table->text('activity_note');
            $table->enum('entry_type', ['manual', 'timer']);
            $table->enum('status', ['draft', 'submitted', 'approved', 'returned']);
            $table->uuid('operation_id')->nullable();
            $table->unsignedInteger('segment_no')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $host->addForeignKey($table, $userKey, 'approved_by', 'timesheet_entries_approver_fk', nullable: true);
            $table->dateTime('approved_at')->nullable();
            $table->text('returned_reason')->nullable();
            $table->timestamps();

            $table->unique(['operation_id', 'segment_no'], 'timesheet_entries_operation_segment_unique');
            $table->index(['user_id', 'work_date'], 'timesheet_entries_user_date_index');
            $table->index(['task_id', 'work_date'], 'timesheet_entries_task_date_index');
            $table->index(['status', 'work_date'], 'timesheet_entries_status_date_index');
            $table->index('work_date', 'timesheet_entries_work_date_index');
        });

        Schema::create('timesheet_timer_sessions', function (Blueprint $table) use ($host, $userKey): void {
            $table->id();
            $host->addForeignKey($table, $userKey, 'user_id', 'timesheet_sessions_user_fk');
            $table->foreignId('task_id')->constrained('timesheet_tasks', indexName: 'timesheet_sessions_task_fk')->restrictOnDelete();
            $table->dateTime('started_at');
            $table->dateTime('stopped_at')->nullable();
            $table->enum('state', ['running', 'pending_note']);
            $table->uuid('operation_id');
            $table->timestamps();
            $table->unique('user_id', 'timesheet_sessions_user_unique');
            $table->unique('operation_id', 'timesheet_sessions_operation_unique');
        });

        Schema::create('timesheet_audit_events', function (Blueprint $table) use ($host, $userKey): void {
            $table->id();
            $host->addForeignKey($table, $userKey, 'actor_id', 'timesheet_audit_actor_fk', nullable: true);
            $table->string('subject_type', 64);
            $table->unsignedBigInteger('subject_id');
            $table->string('event', 64);
            $table->text('reason')->nullable();
            $table->json('metadata');
            $table->dateTime('created_at');
            $table->index(['subject_type', 'subject_id'], 'timesheet_audit_subject_index');
            $table->index(['actor_id', 'created_at'], 'timesheet_audit_actor_date_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('timesheet_audit_events');
        Schema::dropIfExists('timesheet_timer_sessions');
        Schema::dropIfExists('timesheet_entries');
    }
};
