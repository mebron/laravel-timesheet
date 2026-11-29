<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Mebron\Timesheet\Enums\ClientType;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Task;

it('migrates master data twice, enforces the hierarchy and rolls back', function (): void {
    $options = [
        '--realpath' => true,
        '--path' => [dirname(__DIR__, 2).'/database/migrations/2026_11_29_000001_create_timesheet_master_data.php'],
    ];

    try {
        expect(Artisan::call('migrate', $options))->toBe(0)
            ->and(Artisan::call('migrate', $options))->toBe(0)
            ->and(Client::query()->where('code', Client::INTERNAL_CODE)->count())->toBe(1);

        $internal = Client::query()->where('code', Client::INTERNAL_CODE)->firstOrFail();
        expect($internal->getAttribute('type'))->toBe(ClientType::Internal)
            ->and(fn () => $internal->delete())->toThrow(DomainException::class)
            ->and(fn () => $internal->forceFill(['code' => 'CHANGED'])->save())->toThrow(DomainException::class);

        $client = new Client;
        $client->forceFill(['name' => 'Synthetic client', 'code' => 'TEST', 'type' => ClientType::External])->save();

        $project = new Project;
        $project->forceFill(['name' => 'Synthetic project', 'code' => 'GENERAL']);
        $client->projects()->save($project);

        $task = new Task;
        $task->forceFill(['name' => 'Synthetic task', 'code' => 'GENERAL']);
        $project->tasks()->save($task);

        expect($task->project()->firstOrFail()->client()->firstOrFail()->is($client))->toBeTrue()
            ->and(fn () => $client->delete())->toThrow(QueryException::class)
            ->and(fn () => $project->delete())->toThrow(QueryException::class)
            ->and(fn () => (new Project)->forceFill([
                'client_id' => $client->getKey(),
                'code' => 'GENERAL',
                'name' => 'Duplicate',
            ])->save())->toThrow(QueryException::class)
            ->and(fn () => (new Task)->forceFill([
                'project_id' => $project->getKey(),
                'code' => 'GENERAL',
                'name' => 'Duplicate',
            ])->save())->toThrow(QueryException::class)
            ->and(fn () => (new Client)->forceFill([
                'code' => 'internal',
                'name' => 'Reserved',
                'type' => ClientType::External,
            ])->save())->toThrow(DomainException::class);
    } finally {
        expect(Artisan::call('migrate:rollback', $options + ['--step' => 1]))->toBe(0);
    }

    expect(Schema::hasTable('timesheet_clients'))->toBeFalse()
        ->and(Schema::hasTable('timesheet_projects'))->toBeFalse()
        ->and(Schema::hasTable('timesheet_tasks'))->toBeFalse();
})->group('database');
