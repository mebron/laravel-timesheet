<div class="relative inline-block" x-data="{ open: false }">
    <button type="button" class="relative rounded p-2" x-on:click="open = ! open" aria-label="Notifications">
        <span aria-hidden="true">&#128276;</span>
        @if ($unreadCount > 0)
            <span class="absolute -right-1 -top-1 rounded-full bg-red-600 px-1.5 text-xs text-white" data-unread-count>{{ $unreadCount }}</span>
        @endif
    </button>
    <div class="absolute right-0 z-10 mt-1 w-72 rounded border border-gray-200 bg-white p-2 shadow" x-show="open" x-cloak>
        @forelse ($recent as $notification)
            <div class="border-b border-gray-100 py-2 text-sm" wire:key="bell-{{ $notification->id }}">
                <p class="font-medium">{{ $notification->data['title'] ?? '' }}</p>
                <p class="text-gray-600">{{ $notification->data['body'] ?? '' }}</p>
                <button type="button" class="text-xs text-blue-700 underline" wire:click="markRead('{{ $notification->id }}')">Mark read</button>
            </div>
        @empty
            <p class="py-2 text-sm text-gray-600">No unread notifications.</p>
        @endforelse
    </div>
</div>
