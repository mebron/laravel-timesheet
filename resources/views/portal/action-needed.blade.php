<div class="rounded-lg border border-amber-200 bg-amber-50 p-4">
    <h3 class="font-semibold">Action needed</h3>
    @forelse ($actions as $action)
        <div class="mt-2 text-sm" data-action-kind="{{ $action->kind }}">
            <span class="font-medium">{{ $action->label }}</span>
            <span class="text-gray-600">&middot; {{ $action->serviceName }}@if ($action->dueDate) &middot; by {{ $action->dueDate->toDateString() }}@endif</span>
        </div>
    @empty
        <p class="mt-2 text-sm text-gray-600">Nothing needs your attention right now.</p>
    @endforelse
</div>
