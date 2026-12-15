<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Portal;

use Illuminate\Contracts\View\View;
use Livewire\Component;
use Mebron\Timesheet\Services\ClientServices\ServiceQueries;

/** Read-only list of the signed-in contact's services. */
final class MyServices extends Component
{
    use ResolvesPortalUser;

    public function mount(): void
    {
        $this->portalUser();
    }

    public function render(): View
    {
        return view('timesheet::portal.my-services', [
            'services' => app(ServiceQueries::class)->portalServices($this->portalUser()),
        ]);
    }
}
