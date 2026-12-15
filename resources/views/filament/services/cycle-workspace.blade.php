@php($t = fn (string $key, array $replace = []) => (string) __('timesheet::services.work.'.$key, $replace))
<x-filament-panels::page>
    <x-filament::section>
        <div class="flex flex-wrap items-center gap-x-8 gap-y-2 text-sm">
            <div><span class="text-gray-500 dark:text-gray-400">{{ $t('client') }}</span> <span class="font-medium">{{ $client }}</span></div>
            <div><span class="text-gray-500 dark:text-gray-400">{{ $t('period') }}</span> <span class="font-medium">{{ $cycle->period_label }}</span></div>
            <div><span class="text-gray-500 dark:text-gray-400">{{ $t('due_date') }}</span> <span class="font-medium">{{ $cycle->due_date?->toDateString() }}</span></div>
            @if ($flagged)
                <x-filament::badge color="danger">{{ $t('flagged') }}</x-filament::badge>
            @endif
            @if ($closurePending)
                <x-filament::badge color="warning">{{ $t('closure_pending') }}</x-filament::badge>
            @endif
        </div>
    </x-filament::section>

    <x-filament::section :heading="$t('stage')">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="px-3 py-2 text-start">{{ $t('stage') }}</th>
                        <th class="px-3 py-2 text-start">{{ $t('planned') }}</th>
                        <th class="px-3 py-2 text-start">{{ $t('actual') }}</th>
                        <th class="px-3 py-2 text-start">{{ $t('status') }}</th>
                        <th class="px-3 py-2 text-start">{{ $t('delay') }}</th>
                        <th class="px-3 py-2"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($cycle->stages as $stage)
                        <tr wire:key="stage-{{ $stage->id }}" class="border-t border-gray-200 dark:border-white/10">
                            <td class="px-3 py-2">{{ $stage->name }}</td>
                            <td class="px-3 py-2">{{ $stage->planned_date?->toDateString() }}</td>
                            <td class="px-3 py-2">{{ $stage->actual_date?->toDateString() }}</td>
                            <td class="px-3 py-2">
                                <x-filament::badge :color="match ($stage->status->value) { 'done' => 'success', 'delayed' => 'danger', 'in_progress' => 'info', default => 'gray' }">{{ $t($stage->status->value) }}</x-filament::badge>
                            </td>
                            <td class="px-3 py-2">
                                @if ($stage->delay_reason)
                                    {{ \Mebron\Timesheet\Filament\Resources\Services\ClientServiceResource::enumLabel($stage->delay_reason) }}
                                    @if ($stage->delay_explanation)
                                        <span class="block text-gray-500 dark:text-gray-400">{{ $stage->delay_explanation }}</span>
                                    @endif
                                @endif
                            </td>
                            <td class="px-3 py-2 text-end">
                                @if ($isOpen)
                                    <x-filament::button size="xs" wire:click="mountAction('updateStage', { stage: {{ $stage->id }} })">{{ $t('update_stage') }}</x-filament::button>
                                    @if ($canManage)
                                        <x-filament::button size="xs" color="gray" wire:click="mountAction('changePlannedDate', { stage: {{ $stage->id }} })">{{ $t('change_planned_date') }}</x-filament::button>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>

    <x-filament::section :heading="$t('documents')">
        @forelse ($cycle->documentRequests as $request)
            <div wire:key="request-{{ $request->id }}" class="flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 py-2 first:border-t-0 dark:border-white/10">
                <div>
                    <span class="font-medium">{{ $request->label }}</span>
                    <x-filament::badge class="ms-2" :color="match ($request->status->value) { 'received' => 'success', 'waived' => 'gray', default => 'warning' }">{{ $t($request->status->value) }}</x-filament::badge>
                </div>
                @if ($isOpen && $request->status === \Mebron\Timesheet\Enums\Services\DocumentRequestStatus::Requested)
                    <div class="flex gap-2">
                        <x-filament::button size="xs" wire:click="mountAction('receiveDocument', { request: {{ $request->id }} })">{{ $t('receive_document') }}</x-filament::button>
                        <x-filament::button size="xs" color="gray" wire:click="mountAction('waiveDocument', { request: {{ $request->id }} })">{{ $t('waive_document') }}</x-filament::button>
                    </div>
                @endif
            </div>
        @empty
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $t('none') }}</p>
        @endforelse
    </x-filament::section>

    <x-filament::section :heading="$t('notes')">
        @forelse ($cycle->notes->sortByDesc('id') as $note)
            <div wire:key="note-{{ $note->id }}" class="border-t border-gray-200 py-2 text-sm first:border-t-0 dark:border-white/10">
                <p>{{ $note->body }}</p>
                <p class="text-gray-500 dark:text-gray-400">
                    {{ $note->created_at?->toDateTimeString() }}
                    @if ($note->filing_reference) &middot; {{ $note->filing_reference }} @endif
                    @if ($note->share_with_client) &middot; {{ $t('share_with_client') }} @endif
                </p>
            </div>
        @empty
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $t('none') }}</p>
        @endforelse
    </x-filament::section>

    <x-filament::section :heading="$t('files')">
        @forelse ($files as $file)
            <div class="border-t border-gray-200 py-2 text-sm first:border-t-0 dark:border-white/10">
                @if ($file['url'])
                    <a href="{{ $file['url'] }}" target="_blank" rel="noopener" class="font-medium text-primary-600 dark:text-primary-400">{{ $file['label'] }}</a>
                @else
                    <span class="font-medium">{{ $file['label'] }}</span>
                @endif
                <span class="text-gray-500 dark:text-gray-400">&middot; {{ $file['kind'] }}</span>
            </div>
        @empty
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $t('none') }}</p>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
