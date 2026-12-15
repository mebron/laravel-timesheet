<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Portal;

use Illuminate\Contracts\View\View;
use Livewire\Component;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Services\ClientServices\ServiceQueries;
use Mebron\Timesheet\Support\Services\OrgToday;

final class ActionNeeded extends Component
{
    use ResolvesPortalUser;

    public function mount(): void
    {
        $this->portalUser();
    }

    public function render(): View
    {
        return view('timesheet::portal.action-needed', [
            'actions' => app(ServiceQueries::class)->portalActions($this->portalUser(), OrgToday::from(app(Clock::class))),
        ]);
    }
}
