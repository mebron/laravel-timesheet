<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Portal;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class NotificationsBell extends Component
{
    use ResolvesPortalUser;

    #[Locked]
    public int $unreadCount = 0;

    public function mount(): void
    {
        $this->portalUser();
        $this->refreshCount();
    }

    public function markRead(string $notificationId): void
    {
        $this->ownNotifications()->whereNull('read_at')->whereKey($notificationId)->update(['read_at' => now()]);
        $this->refreshCount();
    }

    public function render(): View
    {
        $this->refreshCount();

        return view('timesheet::portal.notifications-bell', [
            'recent' => $this->ownNotifications()->whereNull('read_at')->latest()->limit(5)->get(),
        ]);
    }

    private function refreshCount(): void
    {
        $this->unreadCount = $this->ownNotifications()->whereNull('read_at')->count();
    }
}
