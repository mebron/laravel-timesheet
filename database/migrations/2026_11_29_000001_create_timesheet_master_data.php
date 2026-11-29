<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('timesheet_clients', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code', 64)->unique();
            $table->enum('type', ['external', 'internal']);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('timesheet_projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('timesheet_clients')->restrictOnDelete();
            $table->string('name');
            $table->string('code', 64);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'code'], 'timesheet_projects_client_code_unique');
        });

        Schema::create('timesheet_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('timesheet_projects')->restrictOnDelete();
            $table->string('name');
            $table->string('code', 64);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['project_id', 'code'], 'timesheet_tasks_project_code_unique');
        });

        $now = now('UTC')->toDateTimeString();
        DB::table('timesheet_clients')->upsert([
            ['code' => 'INTERNAL', 'name' => 'Internal', 'type' => 'internal', 'created_at' => $now, 'updated_at' => $now],
        ], ['code'], ['code']);
    }

    public function down(): void
    {
        Schema::dropIfExists('timesheet_tasks');
        Schema::dropIfExists('timesheet_projects');
        Schema::dropIfExists('timesheet_clients');
    }
};
