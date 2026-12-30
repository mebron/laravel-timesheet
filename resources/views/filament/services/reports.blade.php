@pushOnce('styles')
    <link rel="stylesheet" href="{{ \Filament\Support\Facades\FilamentAsset::getStyleHref('timesheet', 'mebron/laravel-timesheet') }}">
@endPushOnce

@php($t = fn (string $key) => (string) __('timesheet::services.reports.'.$key))
<x-filament-panels::page>
    <x-filament::section>
        <dl class="timesheet-stat-grid">
            @foreach (['overdue', 'due_7', 'awaiting_client', 'docs_expiring_30'] as $stat)
                <div>
                    <dt class="timesheet-muted">{{ $t($stat) }}</dt>
                    <dd class="timesheet-stat-value" data-stat="{{ $stat }}">{{ $dashboard[$stat] }}</dd>
                </div>
            @endforeach
        </dl>
        @if ($dashboard['open_by_staff'] !== [])
            <h3 class="timesheet-strong timesheet-space-above">{{ $t('open_by_staff') }}</h3>
            <ul>
                @foreach ($dashboard['open_by_staff'] as $label => $count)
                    <li wire:key="staff-{{ $loop->index }}">{{ $label }}: {{ $count }}</li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    <x-filament::section>
        <div class="timesheet-actions timesheet-space-below">
            @foreach ($reports as $option)
                <x-filament::button size="sm" color="gray" :aria-pressed="$report === $option->value ? 'true' : 'false'"
                    wire:click="changeReport('{{ $option->value }}')">{{ $option->title() }}</x-filament::button>
            @endforeach
        </div>
        <form wire:submit="applyFilters">
            {{ $this->form }}
            <div class="timesheet-space-above">
                <x-filament::button type="submit">{{ $t('apply') }}</x-filament::button>
            </div>
        </form>
    </x-filament::section>

    <x-filament::section>
        <div class="timesheet-table-scroll">
            <table class="timesheet-table">
                <thead>
                    <tr>
                        @foreach ($columns as $column)
                            <th scope="col">{{ $column }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr wire:key="row-{{ $rowPage }}-{{ $loop->index }}">
                            @foreach ($row as $cell)
                                <td>{{ $cell }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ max(1, count($columns)) }}">{{ $t('no_rows') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="timesheet-actions timesheet-space-above">
            @if ($rowPage > 1)
                <x-filament::button size="sm" color="gray" wire:click="changeRowPage(-1)">{{ $t('previous') }}</x-filament::button>
            @endif
            @if ($hasMore)
                <x-filament::button size="sm" color="gray" wire:click="changeRowPage(1)">{{ $t('next') }}</x-filament::button>
            @endif
        </div>
    </x-filament::section>
</x-filament-panels::page>
