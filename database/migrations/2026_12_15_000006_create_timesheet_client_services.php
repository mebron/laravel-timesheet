<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DelayReason;
use Mebron\Timesheet\Enums\Services\DeliverableKind;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Support\HostUser;

return new class extends Migration
{
    public function up(): void
    {
        $host = app(HostUser::class);
        $userKey = $host->foreignKeyDefinition();

        Schema::create('timesheet_client_services', function (Blueprint $table) use ($host, $userKey): void {
            $table->id();
            $table->foreignId('client_id')->constrained('timesheet_clients', indexName: 'timesheet_services_client_fk')->restrictOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('timesheet_service_templates', indexName: 'timesheet_services_template_fk')->restrictOnDelete();
            $table->foreignId('project_id')->constrained('timesheet_projects', indexName: 'timesheet_services_project_fk')->restrictOnDelete();
            $table->string('name');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->enum('frequency', array_column(Frequency::cases(), 'value'));
            $host->addForeignKey($table, $userKey, 'assigned_user_id', 'timesheet_services_assignee_fk');
            $host->addForeignKey($table, $userKey, 'reviewer_user_id', 'timesheet_services_reviewer_fk', nullable: true);
            $table->string('referral_partner')->nullable();
            $table->text('remarks')->nullable();
            $table->json('field_values')->nullable();
            $table->json('due_rule')->nullable();
            $table->unsignedTinyInteger('fy_end_month')->nullable();
            $table->enum('status', array_column(ServiceStatus::cases(), 'value'))->default(ServiceStatus::Active->value);
            $table->text('discontinued_reason')->nullable();
            $table->dateTime('discontinued_at')->nullable();
            $table->timestamps();
            $table->unique('project_id', 'timesheet_services_project_unique');
            $table->index(['client_id', 'status'], 'timesheet_services_client_status_index');
            $table->index(['assigned_user_id', 'status'], 'timesheet_services_assignee_status_index');
        });

        Schema::create('timesheet_service_cycles', function (Blueprint $table) use ($host, $userKey): void {
            $table->id();
            $table->foreignId('client_service_id')->constrained('timesheet_client_services', indexName: 'timesheet_cycles_service_fk')->restrictOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->string('period_label', 64);
            $table->date('due_date');
            $table->date('original_due_date');
            $table->enum('status', array_column(CycleStatus::cases(), 'value'))->default(CycleStatus::Open->value);
            $host->addForeignKey($table, $userKey, 'closure_requested_by', 'timesheet_cycles_requester_fk', nullable: true);
            $table->dateTime('closure_requested_at')->nullable();
            $host->addForeignKey($table, $userKey, 'closed_by', 'timesheet_cycles_closer_fk', nullable: true);
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['client_service_id', 'period_start'], 'timesheet_cycles_service_period_unique');
            $table->index(['status', 'due_date'], 'timesheet_cycles_status_due_index');
        });

        Schema::create('timesheet_cycle_stages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cycle_id')->constrained('timesheet_service_cycles', indexName: 'timesheet_cycle_stages_cycle_fk')->restrictOnDelete();
            $table->string('name');
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_filing')->default(false);
            $table->enum('awaits_client', array_column(AwaitsClient::cases(), 'value'))->nullable();
            $table->date('planned_date')->nullable();
            $table->date('original_planned_date')->nullable();
            $table->date('actual_date')->nullable();
            $table->enum('status', array_column(StageStatus::cases(), 'value'))->default(StageStatus::Pending->value);
            $table->enum('delay_reason', array_column(DelayReason::cases(), 'value'))->nullable();
            $table->text('delay_explanation')->nullable();
            $table->dateTime('last_reminded_at')->nullable();
            $table->timestamps();
            $table->index(['cycle_id', 'position'], 'timesheet_cycle_stages_position_index');
            $table->index(['status', 'planned_date'], 'timesheet_cycle_stages_status_planned_index');
        });

        Schema::create('timesheet_stage_date_changes', function (Blueprint $table) use ($host, $userKey): void {
            $table->id();
            $table->foreignId('stage_id')->constrained('timesheet_cycle_stages', indexName: 'timesheet_date_changes_stage_fk')->restrictOnDelete();
            $table->string('field', 32);
            $table->string('old_value')->nullable();
            $table->string('new_value')->nullable();
            $table->text('reason')->nullable();
            $table->enum('delay_reason', array_column(DelayReason::cases(), 'value'))->nullable();
            $host->addForeignKey($table, $userKey, 'actor_id', 'timesheet_date_changes_actor_fk', nullable: true);
            $table->dateTime('created_at');
            $table->index('stage_id', 'timesheet_date_changes_stage_index');
        });

        Schema::create('timesheet_cycle_notes', function (Blueprint $table) use ($host, $userKey): void {
            $table->id();
            $table->foreignId('cycle_id')->constrained('timesheet_service_cycles', indexName: 'timesheet_cycle_notes_cycle_fk')->restrictOnDelete();
            $host->addForeignKey($table, $userKey, 'author_id', 'timesheet_cycle_notes_author_fk');
            $table->text('body');
            $table->string('filing_reference')->nullable();
            $table->boolean('share_with_client')->default(false);
            $table->dateTime('created_at');
            $table->index('cycle_id', 'timesheet_cycle_notes_cycle_index');
        });

        Schema::create('timesheet_cycle_deliverables', function (Blueprint $table) use ($host, $userKey): void {
            $table->id();
            $table->foreignId('cycle_id')->constrained('timesheet_service_cycles', indexName: 'timesheet_deliverables_cycle_fk')->restrictOnDelete();
            $table->enum('kind', array_column(DeliverableKind::cases(), 'value'));
            $table->string('label');
            $table->string('host_reference');
            $host->addForeignKey($table, $userKey, 'uploaded_by', 'timesheet_deliverables_uploader_fk');
            $table->dateTime('created_at');
            $table->index(['cycle_id', 'kind'], 'timesheet_deliverables_cycle_kind_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('timesheet_cycle_deliverables');
        Schema::dropIfExists('timesheet_cycle_notes');
        Schema::dropIfExists('timesheet_stage_date_changes');
        Schema::dropIfExists('timesheet_cycle_stages');
        Schema::dropIfExists('timesheet_service_cycles');
        Schema::dropIfExists('timesheet_client_services');
    }
};
