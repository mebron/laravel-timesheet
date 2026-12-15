<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\FieldType;
use Mebron\Timesheet\Enums\Services\Frequency;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('timesheet_clients', function (Blueprint $table): void {
            $table->string('host_key', 191)->nullable();
            $table->unique('host_key', 'timesheet_clients_host_key_unique');
        });

        Schema::create('timesheet_service_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code', 64)->unique('timesheet_service_templates_code_unique');
            $table->text('description')->nullable();
            $table->enum('frequency', array_column(Frequency::cases(), 'value'));
            $table->boolean('is_custom')->default(false);
            $table->json('due_rule')->nullable();
            $table->json('reminder_settings')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('timesheet_service_template_fields', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('template_id')->constrained('timesheet_service_templates', indexName: 'timesheet_template_fields_template_fk')->restrictOnDelete();
            $table->string('key', 64);
            $table->string('label');
            $table->enum('type', array_column(FieldType::cases(), 'value'));
            $table->json('options')->nullable();
            $table->boolean('required')->default(false);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['template_id', 'key'], 'timesheet_template_fields_key_unique');
        });

        Schema::create('timesheet_service_template_stages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('template_id')->constrained('timesheet_service_templates', indexName: 'timesheet_template_stages_template_fk')->restrictOnDelete();
            $table->string('name');
            $table->unsignedInteger('position')->default(0);
            $table->integer('offset_days')->nullable();
            $table->boolean('is_filing')->default(false);
            $table->enum('awaits_client', array_column(AwaitsClient::cases(), 'value'))->nullable();
            $table->timestamps();
            $table->index(['template_id', 'position'], 'timesheet_template_stages_position_index');
        });

        Schema::create('timesheet_service_template_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('template_id')->constrained('timesheet_service_templates', indexName: 'timesheet_template_docs_template_fk')->restrictOnDelete();
            $table->string('document_type', 64);
            $table->string('label');
            $table->boolean('required')->default(true);
            $table->timestamps();
            $table->unique(['template_id', 'document_type'], 'timesheet_template_docs_type_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('timesheet_service_template_documents');
        Schema::dropIfExists('timesheet_service_template_stages');
        Schema::dropIfExists('timesheet_service_template_fields');
        Schema::dropIfExists('timesheet_service_templates');

        Schema::table('timesheet_clients', function (Blueprint $table): void {
            $table->dropUnique('timesheet_clients_host_key_unique');
            $table->dropColumn('host_key');
        });
    }
};
