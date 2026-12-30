<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Models\AuditEvent;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Services\ClientServices\TemplateService;
use Mebron\Timesheet\Services\MasterDataService;
use Mebron\Timesheet\Tests\RecordsFixture;

function withUnarchiveFixture(Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        $manager = $fixture->employee();
        $other = $fixture->employee();
        Gate::define('timesheet.manage', fn ($actor) => $actor->is($manager));
        Gate::define('timesheet.services.manage', fn ($actor) => $actor->is($manager));
        $test($manager, $other);
    } finally {
        $fixture->down();
    }
}

it('unarchives master data for managers only and leaves archived children alone', function (): void {
    withUnarchiveFixture(function ($manager, $other): void {
        $service = app(MasterDataService::class);
        $project = Project::factory()->for(Client::factory())->create();
        $task = Task::factory()->for($project)->create();
        $service->archive($manager, $project);
        $service->archive($manager, $task);

        expect(fn () => $service->unarchive($other, $project))->toThrow(AuthorizationException::class);
        $service->unarchive($manager, $project);
        $service->unarchive($manager, $project);

        expect($project->fresh()->getAttribute('archived_at'))->toBeNull()
            ->and($task->fresh()->getAttribute('archived_at'))->not->toBeNull()
            ->and(AuditEvent::query()->where('event', 'unarchived')->count())->toBe(1);
    });
});

it('keeps the project of a discontinued service archived', function (): void {
    withUnarchiveFixture(function ($manager): void {
        $service = ClientService::factory()->create(['status' => ServiceStatus::Discontinued, 'assigned_user_id' => $manager->getKey()]);
        $project = $service->project()->firstOrFail();
        app(MasterDataService::class)->archive($manager, $project);

        expect(fn () => app(MasterDataService::class)->unarchive($manager, $project))->toThrow(DomainException::class, 'service_discontinued')
            ->and($project->fresh()->getAttribute('archived_at'))->not->toBeNull();
    });
});

it('unarchives a service template for managers only', function (): void {
    withUnarchiveFixture(function ($manager, $other): void {
        $template = ServiceTemplate::factory()->create();
        $id = (int) $template->getKey();
        $service = app(TemplateService::class);
        $service->archive($manager, $id);

        expect(fn () => $service->unarchive($other, $id))->toThrow(AuthorizationException::class);
        $service->unarchive($manager, $id);

        expect($template->fresh()->getAttribute('archived_at'))->toBeNull()
            ->and(AuditEvent::query()->where('event', 'unarchived')->count())->toBe(1);
    });
});
