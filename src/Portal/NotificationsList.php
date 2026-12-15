<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Portal;

use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

final class NotificationsList extends Component
{
    use ResolvesPortalUser;
    use WithPagination;

    public function mount(): void
    {
        $this->portalUser();
    }

    public function markRead(string $notificationId): void
    {
        $this->ownNotifications()->whereNull('read_at')->whereKey($notificationId)->update(['read_at' => now()]);
    }

    public function markAllRead(): void
    {
        $this->ownNotifications()->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function render(): View
    {
        return view('timesheet::portal.notifications-list', [
            'notifications' => $this->ownNotifications()->latest()->paginate(20),
        ]);
    }
}
