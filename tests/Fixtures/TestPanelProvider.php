<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Tests\Fixtures;

use Filament\Http\Middleware\Authenticate;
use Filament\Panel;
use Filament\PanelProvider;
use Mebron\Timesheet\Filament\TimesheetPlugin;

final class TestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->default()->id('staff')->path('staff')->login()
            ->authMiddleware([Authenticate::class])
            ->plugin(new TimesheetPlugin);
    }
}
