<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Filament\Pages\Services\ServiceReportsPage;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Tests\Fixtures\TestClock;
use Mebron\Timesheet\Tests\RecordsFixture;

function withReportsPanel(Closure $test): void
{
    $fixture = new RecordsFixture;
    $fixture->up();

    try {
        app()->instance(Clock::class, new TestClock(CarbonImmutable::parse('2026-05-10 09:00:00', 'UTC')));
        $reporter = $fixture->employee();
        $other = $fixture->employee();
        Gate::define('timesheet.services.reports', fn ($user) => $user->is($reporter));
        Filament::setCurrentPanel('staff');
        Filament::bootCurrentPanel();
        $test($reporter, $other);
    } finally {
        $fixture->down();
    }
}

it('shows the dashboard numbers to a reporter', function (): void {
    withReportsPanel(function ($reporter): void {
        $service = ClientService::factory()->create(['assigned_user_id' => $reporter->getAuthIdentifier(), 'name' => 'GST filing']);
        ServiceCycle::factory()->create(['client_service_id' => $service->getKey(), 'due_date' => '2026-05-01', 'original_due_date' => '2026-05-01']);
        $second = ClientService::factory()->create(['assigned_user_id' => $reporter->getAuthIdentifier(), 'name' => 'TDS']);
        ServiceCycle::factory()->create(['client_service_id' => $second->getKey(), 'due_date' => '2026-05-12', 'original_due_date' => '2026-05-12']);

        $this->actingAs($reporter);
        Livewire::test(ServiceReportsPage::class)->assertOk()
            ->assertSeeHtml('data-stat="overdue">1<')
            ->assertSeeHtml('data-stat="due_7">1<')
            ->assertSee('Compliance calendar');
    });
});

it('switches to the delay report and shows its columns', function (): void {
    withReportsPanel(function ($reporter): void {
        $this->actingAs($reporter);
        Livewire::test(ServiceReportsPage::class)
            ->call('changeReport', 'delay')
            ->assertSee('Days late')->assertSee('Original planned');
    });
});

it('shows range errors on the filter fields', function (): void {
    withReportsPanel(function ($reporter): void {
        $this->actingAs($reporter);
        Livewire::test(ServiceReportsPage::class)
            ->set('filters.from', '2026-05-10')->set('filters.to', '2026-05-01')->call('applyFilters')
            ->assertHasErrors(['filters.to']);
    });
});

it('streams the excel and pdf exports', function (): void {
    withReportsPanel(function ($reporter): void {
        $this->actingAs($reporter);
        Livewire::test(ServiceReportsPage::class)
            ->callAction('exportXlsx')->assertFileDownloaded('service-compliance-calendar.xlsx')
            ->callAction('exportPdf')->assertFileDownloaded('service-compliance-calendar.pdf');
    });
});

it('forbids non-reporters', function (): void {
    withReportsPanel(function ($reporter, $other): void {
        $this->actingAs($other);
        Livewire::test(ServiceReportsPage::class)->assertForbidden();
    });
});
