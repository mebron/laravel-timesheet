@pushOnce('styles')
    <link rel="stylesheet" href="{{ \Filament\Support\Facades\FilamentAsset::getStyleHref('timesheet', 'mebron/laravel-timesheet') }}">
@endPushOnce

@php($t = fn (string $key, array $replace = []) => (string) __('timesheet::services.work.'.$key, $replace))
<x-filament-panels::page>
    <x-filament::section>
        <div class="timesheet-meta">
            <div><span class="timesheet-muted">{{ $t('client') }}</span> <span class="timesheet-strong">{{ $client }}</span></div>
            <div><span class="timesheet-muted">{{ $t('period') }}</span> <span class="timesheet-strong">{{ $cycle->period_label }}</span></div>
            <div><span class="timesheet-muted">{{ $t('due_date') }}</span> <span class="timesheet-strong">{{ $cycle->due_date?->toDateString() }}</span></div>
            @if ($flagged)
                <x-filament::badge color="danger">{{ $t('flagged') }}</x-filament::badge>
            @endif
            @if ($closurePending)
                <x-filament::badge color="warning">{{ $t('closure_pending') }}</x-filament::badge>
            @endif
        </div>
    </x-filament::section>

    <x-filament::section :heading="$t('stage')">
        <div class="timesheet-table-scroll">
            <table class="timesheet-table">
                <thead>
                    <tr>
                        <th>{{ $t('stage') }}</th>
                        <th>{{ $t('planned') }}</th>
                        <th>{{ $t('actual') }}</th>
                        <th>{{ $t('status') }}</th>
                        <th>{{ $t('delay') }}</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($cycle->stages as $stage)
                        <tr wire:key="stage-{{ $stage->id }}">
                            <td>{{ $stage->name }}</td>
                            <td>{{ $stage->planned_date?->toDateString() }}</td>
                            <td>{{ $stage->actual_date?->toDateString() }}</td>
                            <td>
                                <x-filament::badge :color="match ($stage->status->value) { 'done' => 'success', 'delayed' => 'danger', 'in_progress' => 'info', default => 'gray' }">{{ $t($stage->status->value) }}</x-filament::badge>
                            </td>
                            <td>
                                @if ($stage->delay_reason)
                                    {{ \Mebron\Timesheet\Filament\Resources\Services\ClientServiceResource::enumLabel($stage->delay_reason) }}
                                    @if ($stage->delay_explanation)
                                        <span class="timesheet-muted timesheet-context">{{ $stage->delay_explanation }}</span>
                                    @endif
                                @endif
                            </td>
                            <td class="timesheet-table-actions">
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
            <div wire:key="request-{{ $request->id }}" class="timesheet-row timesheet-row-split">
                <div>
                    <span class="timesheet-strong">{{ $request->label }}</span>
                    <x-filament::badge :color="match ($request->status->value) { 'received' => 'success', 'waived' => 'gray', default => 'warning' }">{{ $t($request->status->value) }}</x-filament::badge>
                </div>
                @if ($isOpen && $request->status === \Mebron\Timesheet\Enums\Services\DocumentRequestStatus::Requested)
                    <div class="timesheet-actions">
                        <x-filament::button size="xs" wire:click="mountAction('receiveDocument', { request: {{ $request->id }} })">{{ $t('receive_document') }}</x-filament::button>
                        <x-filament::button size="xs" color="gray" wire:click="mountAction('waiveDocument', { request: {{ $request->id }} })">{{ $t('waive_document') }}</x-filament::button>
                    </div>
                @endif
            </div>
        @empty
            <p class="timesheet-muted">{{ $t('none') }}</p>
        @endforelse
    </x-filament::section>

    <x-filament::section :heading="$t('notes')">
        @forelse ($cycle->notes->sortByDesc('id') as $note)
            <div wire:key="note-{{ $note->id }}" class="timesheet-row">
                <p>{{ $note->body }}</p>
                <p class="timesheet-muted">
                    {{ $note->created_at?->toDateTimeString() }}
                    @if ($note->filing_reference) &middot; {{ $note->filing_reference }} @endif
                    @if ($note->share_with_client) &middot; {{ $t('share_with_client') }} @endif
                </p>
            </div>
        @empty
            <p class="timesheet-muted">{{ $t('none') }}</p>
        @endforelse
    </x-filament::section>

    <x-filament::section :heading="$t('files')">
        @forelse ($files as $file)
            <div class="timesheet-row">
                @if ($file['url'])
                    <a href="{{ $file['url'] }}" target="_blank" rel="noopener" class="timesheet-link">{{ $file['label'] }}</a>
                @else
                    <span class="timesheet-strong">{{ $file['label'] }}</span>
                @endif
                <span class="timesheet-muted">&middot; {{ $file['kind'] }}</span>
            </div>
        @empty
            <p class="timesheet-muted">{{ $t('none') }}</p>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
