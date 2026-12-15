<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use InvalidArgumentException;
use Mebron\Timesheet\Contracts\Services\ServiceUrls;
use Mebron\Timesheet\Filament\Pages\ReportsPage;
use Mebron\Timesheet\Filament\Pages\ReviewPage;
use Mebron\Timesheet\Filament\Pages\Services\CycleWorkspacePage;
use Mebron\Timesheet\Filament\Pages\Services\MyWorkPage;
use Mebron\Timesheet\Filament\Pages\Services\ServiceReportsPage;
use Mebron\Timesheet\Filament\Pages\SettingsPage;
use Mebron\Timesheet\Filament\Pages\TimesheetPage;
use Mebron\Timesheet\Filament\Resources\ClientResource;
use Mebron\Timesheet\Filament\Resources\ProjectResource;
use Mebron\Timesheet\Filament\Resources\Services\ClientServiceResource;
use Mebron\Timesheet\Filament\Resources\Services\ServiceTemplateResource;
use Mebron\Timesheet\Filament\Resources\TaskResource;
use Mebron\Timesheet\Filament\Support\FilamentServiceUrls;

final class TimesheetPlugin implements Plugin
{
    public const string ID = 'mebron-timesheet';

    public function getId(): string
    {
        return self::ID;
    }

    public function register(Panel $panel): void
    {
        $scope = config('timesheet.panel_id');
        if (($scope !== null && $scope !== $panel->getId()) || $panel->hasPlugin($this->getId())) {
            return;
        }

        $guard = config('timesheet.guard') ?? config('auth.defaults.guard');
        if ($guard !== $panel->getAuthGuard()) {
            throw new InvalidArgumentException('The timesheet guard must match the selected Filament panel authentication guard.');
        }

        $panel->pages([TimesheetPage::class, ReviewPage::class, ReportsPage::class, SettingsPage::class]);
        $panel->resources([ClientResource::class, ProjectResource::class, TaskResource::class]);
        if (config('timesheet.features.services')) {
            $panel->resources([ServiceTemplateResource::class, ClientServiceResource::class]);
            $panel->pages([MyWorkPage::class, CycleWorkspacePage::class, ServiceReportsPage::class]);
            app()->bind(ServiceUrls::class, FilamentServiceUrls::class);
        }
        FilamentAsset::register([
            Css::make('timesheet', __DIR__.'/../../resources/css/timesheet.css')->loadedOnRequest(),
        ], package: 'mebron/laravel-timesheet');
    }

    public function boot(Panel $panel): void
    {
        if ($panel->hasTenancy() && in_array(TimesheetPage::class, $panel->getPages(), true)) {
            throw new InvalidArgumentException('Timesheet requires a single-organization Filament panel.');
        }
    }

    public static function isPanelActive(?Panel $panel): bool
    {
        $scope = config('timesheet.panel_id');
        $guard = config('timesheet.guard') ?? config('auth.defaults.guard');

        return $panel !== null && ! $panel->hasTenancy() && $panel->hasPlugin(self::ID)
            && ($scope === null || $scope === $panel->getId()) && $guard === $panel->getAuthGuard();
    }
}
