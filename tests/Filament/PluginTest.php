<?php

declare(strict_types=1);

use Filament\Panel;
use Mebron\Timesheet\Filament\Pages\ReportsPage;
use Mebron\Timesheet\Filament\Pages\ReviewPage;
use Mebron\Timesheet\Filament\Pages\Services\CycleWorkspacePage;
use Mebron\Timesheet\Filament\Pages\Services\MyWorkPage;
use Mebron\Timesheet\Filament\Pages\Services\ServiceReportsPage;
use Mebron\Timesheet\Filament\Pages\SettingsPage;
use Mebron\Timesheet\Filament\Pages\TimesheetPage;
use Mebron\Timesheet\Filament\TimesheetPlugin;

it('registers translated timesheet navigation once and only for the configured panel', function (): void {
    config()->set('timesheet.panel_id', 'staff');
    config()->set('timesheet.guard', 'web');

    $panel = Panel::make()->id('staff')->authGuard('web');
    $panel->plugin(new TimesheetPlugin)->plugin(new TimesheetPlugin);

    $other = Panel::make()->id('another');
    $other->plugin(new TimesheetPlugin);

    expect($panel->getPages())->toBe([TimesheetPage::class, ReviewPage::class, ReportsPage::class, SettingsPage::class, MyWorkPage::class, CycleWorkspacePage::class, ServiceReportsPage::class])
        ->and($other->getPages())->toBe([])
        ->and(TimesheetPage::getNavigationLabel())->toBe('Timesheet')
        ->and(TimesheetPage::getNavigationGroup())->toBe('Time tracking')
        ->and(TimesheetPage::canAccess())->toBeFalse();
});

it('rejects registering the selected panel under a different guard', function (): void {
    config()->set('timesheet.guard', 'staff');

    expect(fn () => Panel::make()->id('staff')->authGuard('web')->plugin(new TimesheetPlugin))
        ->toThrow(InvalidArgumentException::class);
});
