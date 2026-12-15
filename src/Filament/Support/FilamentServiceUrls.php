<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Support;

use Filament\Facades\Filament;
use Mebron\Timesheet\Contracts\Services\ServiceUrls;
use Mebron\Timesheet\Filament\Pages\Services\CycleWorkspacePage;
use Mebron\Timesheet\Filament\TimesheetPlugin;

/** Links into the panel that runs the timesheet plugin; usable outside a panel request (queue, scheduler). */
final class FilamentServiceUrls implements ServiceUrls
{
    public function cycleWorkspace(int $cycleId): ?string
    {
        foreach (Filament::getPanels() as $panel) {
            if (TimesheetPlugin::isPanelActive($panel)) {
                return CycleWorkspacePage::getUrl(['cycle' => $cycleId], panel: $panel->getId());
            }
        }

        return null;
    }
}
