<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('timesheet_published_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('timesheet_clients', indexName: 'timesheet_published_files_client_fk')->restrictOnDelete();
            $table->string('disk', 64);
            $table->string('path', 1024);
            $table->string('label');
            $table->boolean('visible_to_client')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('timesheet_published_files');
    }
};
