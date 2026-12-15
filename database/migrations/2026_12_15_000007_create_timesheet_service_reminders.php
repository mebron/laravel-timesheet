<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Mebron\Timesheet\Enums\Services\DocumentRequestStatus;
use Mebron\Timesheet\Support\HostUser;

return new class extends Migration
{
    public function up(): void
    {
        $host = app(HostUser::class);
        $userKey = $host->foreignKeyDefinition();

        Schema::create('timesheet_document_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cycle_id')->constrained('timesheet_service_cycles', indexName: 'timesheet_doc_requests_cycle_fk')->restrictOnDelete();
            $table->string('document_type', 64);
            $table->string('label');
            $table->enum('status', array_column(DocumentRequestStatus::cases(), 'value'))->default(DocumentRequestStatus::Requested->value);
            $table->dateTime('requested_at');
            $table->dateTime('received_at')->nullable();
            $table->string('host_document_reference')->nullable();
            $table->dateTime('last_reminded_at')->nullable();
            $table->timestamps();
            $table->index(['cycle_id', 'status'], 'timesheet_doc_requests_cycle_status_index');
        });

        Schema::create('timesheet_client_documents', function (Blueprint $table) use ($host, $userKey): void {
            $table->id();
            $table->foreignId('client_id')->constrained('timesheet_clients', indexName: 'timesheet_client_docs_client_fk')->restrictOnDelete();
            $table->string('type', 64);
            $table->string('label');
            $table->string('path', 500);
            $table->string('disk', 64);
            $table->date('expires_on')->nullable();
            $host->addForeignKey($table, $userKey, 'uploaded_by', 'timesheet_client_docs_uploader_fk');
            $table->timestamps();
            $table->index(['client_id', 'type'], 'timesheet_client_docs_client_type_index');
            $table->index('expires_on', 'timesheet_client_docs_expiry_index');
        });

        Schema::create('timesheet_reminder_snoozes', function (Blueprint $table) use ($host, $userKey): void {
            $table->id();
            $host->addForeignKey($table, $userKey, 'user_id', 'timesheet_snoozes_user_fk');
            $table->string('notifiable_key', 191);
            $table->dateTime('snoozed_until');
            $table->timestamps();
            $table->unique(['user_id', 'notifiable_key'], 'timesheet_snoozes_user_key_unique');
        });

        Schema::create('timesheet_reminder_log', function (Blueprint $table) use ($host, $userKey): void {
            $table->id();
            $table->string('reminder_type', 64);
            $table->string('subject_type', 64);
            $table->unsignedBigInteger('subject_id');
            $host->addForeignKey($table, $userKey, 'recipient_id', 'timesheet_reminder_log_recipient_fk');
            $table->date('sent_on');
            $table->unique(['reminder_type', 'subject_type', 'subject_id', 'recipient_id', 'sent_on'], 'timesheet_reminder_log_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('timesheet_reminder_log');
        Schema::dropIfExists('timesheet_reminder_snoozes');
        Schema::dropIfExists('timesheet_client_documents');
        Schema::dropIfExists('timesheet_document_requests');
    }
};
