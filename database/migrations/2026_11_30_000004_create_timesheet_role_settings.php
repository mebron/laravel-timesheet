<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mebron\Timesheet\Support\HostUser;

return new class extends Migration
{
    public function up(): void
    {
        $host = app(HostUser::class);
        $userKey = $host->foreignKeyDefinition();

        Schema::create('timesheet_role_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('staff_role')->nullable();
            $table->string('client_role')->nullable();
        });

        Schema::create('timesheet_client_contacts', function (Blueprint $table) use ($host, $userKey): void {
            $table->foreignId('client_id')->primary()->constrained('timesheet_clients', indexName: 'timesheet_contacts_client_fk')->restrictOnDelete();
            $host->addForeignKey($table, $userKey, 'user_id', 'timesheet_contacts_user_fk');
            $table->index('user_id', 'timesheet_contacts_user_idx');
        });

        DB::table('timesheet_role_settings')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('timesheet_client_contacts');
        Schema::dropIfExists('timesheet_role_settings');
    }
};
