@php($t = fn (string $key) => (string) __('timesheet::services.reports.'.$key))
<x-filament-panels::page>
    <x-filament::section>
        <dl class="grid grid-cols-2 gap-4 lg:grid-cols-4">
            @foreach (['overdue', 'due_7', 'awaiting_client', 'docs_expiring_30'] as $stat)
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ $t($stat) }}</dt>
                    <dd class="text-2xl font-semibold" data-stat="{{ $stat }}">{{ $dashboard[$stat] }}</dd>
                </div>
            @endforeach
        </dl>
        @if ($dashboard['open_by_staff'] !== [])
            <h3 class="mt-4 text-sm font-medium">{{ $t('open_by_staff') }}</h3>
            <ul class="text-sm">
                @foreach ($dashboard['open_by_staff'] as $label => $count)
                    <li wire:key="staff-{{ $loop->index }}">{{ $label }}: {{ $count }}</li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    <x-filament::section>
        <div class="mb-4 flex flex-wrap gap-2">
            @foreach ($reports as $option)
                <x-filament::button size="sm" color="gray" :aria-pressed="$report === $option->value ? 'true' : 'false'"
                    wire:click="changeReport('{{ $option->value }}')">{{ $option->title() }}</x-filament::button>
            @endforeach
        </div>
        <form wire:submit="applyFilters">
            {{ $this->form }}
            <div class="mt-4">
                <x-filament::button type="submit">{{ $t('apply') }}</x-filament::button>
            </div>
        </form>
    </x-filament::section>

    <x-filament::section>
        <div class="overflow-x-auto">
            <table class="w-full text-start text-sm">
                <thead class="text-gray-500 dark:text-gray-400">
                    <tr>
                        @foreach ($columns as $column)
                            <th scope="col" class="px-3 py-2 text-start">{{ $column }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr wire:key="row-{{ $rowPage }}-{{ $loop->index }}" class="border-t border-gray-200 dark:border-white/10">
                            @foreach ($row as $cell)
                                <td class="px-3 py-2">{{ $cell }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ max(1, count($columns)) }}" class="px-3 py-2">{{ $t('no_rows') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4 flex gap-2">
            @if ($rowPage > 1)
                <x-filament::button size="sm" color="gray" wire:click="changeRowPage(-1)">{{ $t('previous') }}</x-filament::button>
            @endif
            @if ($hasMore)
                <x-filament::button size="sm" color="gray" wire:click="changeRowPage(1)">{{ $t('next') }}</x-filament::button>
            @endif
        </div>
    </x-filament::section>
</x-filament-panels::page>
