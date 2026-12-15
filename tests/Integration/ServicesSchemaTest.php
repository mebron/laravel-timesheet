<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Models\Services\TemplateStage;
use Mebron\Timesheet\Tests\Fixtures\Models\HostEmployee;
use Mebron\Timesheet\Tests\RecordsFixture;

const SERVICE_TABLES = [
    'timesheet_service_templates',
    'timesheet_service_template_fields',
    'timesheet_service_template_stages',
    'timesheet_service_template_documents',
    'timesheet_client_services',
    'timesheet_service_cycles',
    'timesheet_cycle_stages',
    'timesheet_stage_date_changes',
    'timesheet_cycle_notes',
    'timesheet_cycle_deliverables',
    'timesheet_document_requests',
    'timesheet_client_documents',
    'timesheet_reminder_snoozes',
    'timesheet_reminder_log',
    'timesheet_published_files',
];

$servicesSchemaScenario = function (): void {
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        foreach (SERVICE_TABLES as $table) {
            expect(Schema::hasTable($table))->toBeTrue($table);
        }
        expect(Schema::hasColumn('timesheet_clients', 'host_key'))->toBeTrue()
            ->and(Schema::hasColumn('timesheet_document_requests', 'is_renewal'))->toBeTrue();

        $assignee = $fixture->employee();
        $template = ServiceTemplate::factory()->create(['frequency' => Frequency::Quarterly]);
        $template->stages()->save((new TemplateStage)->forceFill(['name' => 'Prepare', 'position' => 2]));
        $template->stages()->save((new TemplateStage)->forceFill(['name' => 'Collect', 'position' => 1]));
        $service = ClientService::factory()->for($template, 'template')->create(['assigned_user_id' => $assignee->getKey()]);
        $cycle = ServiceCycle::factory()->for($service, 'service')->create();
        $stage = CycleStage::factory()->for($cycle, 'cycle')->create();

        expect($template->stages->pluck('name')->all())->toBe(['Collect', 'Prepare'])
            ->and($service->template->is($template))->toBeTrue()
            ->and($service->client)->toBeInstanceOf(Client::class)
            ->and($service->project->client_id)->toBe($service->client_id)
            ->and($service->assignee)->toBeInstanceOf(HostEmployee::class)
            ->and($service->reviewer)->toBeNull()
            ->and($service->frequency)->toBe(Frequency::Quarterly)
            ->and($service->cycles->first()->is($cycle))->toBeTrue()
            ->and($cycle->service->is($service))->toBeTrue()
            ->and($cycle->status)->toBe(CycleStatus::Open)
            ->and($cycle->stages->first()->is($stage))->toBeTrue()
            ->and($stage->status)->toBe(StageStatus::Pending)
            ->and($stage->cycle->is($cycle))->toBeTrue()
            ->and($service->client->services->first()->is($service))->toBeTrue();

        $client = $service->client;
        expect($client->contact())->toBeNull();
        $client->forceFill(['host_key' => (string) $assignee->getKey()])->save();
        expect($client->contact())->toBeNull();
        DB::table('timesheet_client_contacts')->insert(['client_id' => $client->getKey(), 'user_id' => $assignee->getKey()]);
        expect($client->contact()?->getKey())->toBe($assignee->getKey());

        expect(fn () => ServiceCycle::factory()->for($service, 'service')->create([
            'period_start' => $cycle->period_start,
        ]))->toThrow(QueryException::class);
    } finally {
        $fixture->down();
    }

    foreach (SERVICE_TABLES as $table) {
        expect(Schema::hasTable($table))->toBeFalse($table);
    }
};

it('migrates and rolls back the services schema', $servicesSchemaScenario);

it('migrates and rolls back the services schema on the selected database', $servicesSchemaScenario)->group('database');
