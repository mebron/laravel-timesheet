<div class="space-y-2">
    <div class="flex justify-end">
        <button type="button" class="text-sm text-blue-700 underline" wire:click="markAllRead">Mark all read</button>
    </div>
    @forelse ($notifications as $notification)
        @php($url = $notification->data['url'] ?? null)
        <div class="rounded border border-gray-200 p-3 text-sm {{ $notification->read_at ? 'bg-white' : 'bg-blue-50' }}" data-notification wire:key="n-{{ $notification->id }}">
            <p class="font-medium">
                @if (is_string($url) && $url !== '')
                    <a class="underline" href="{{ $url }}">{{ $notification->data['title'] ?? '' }}</a>
                @else
                    {{ $notification->data['title'] ?? '' }}
                @endif
            </p>
            <p class="text-gray-600">{{ $notification->data['body'] ?? '' }}</p>
            @unless ($notification->read_at)
                <button type="button" class="text-xs text-blue-700 underline" wire:click="markRead('{{ $notification->id }}')">Mark read</button>
            @endunless
        </div>
    @empty
        <p class="text-sm text-gray-600">No notifications.</p>
    @endforelse
    {{ $notifications->links() }}
</div>
