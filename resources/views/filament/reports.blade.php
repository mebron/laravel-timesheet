@pushOnce('styles')
    <link rel="stylesheet" href="{{ \Filament\Support\Facades\FilamentAsset::getStyleHref('timesheet', 'mebron/laravel-timesheet') }}">
@endPushOnce

<x-filament-panels::page>
    <x-filament::section>
        <form wire:submit="applyFilters" class="timesheet-filter-form">
            {{ $this->form }}
            <div class="timesheet-toolbar">
                <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="applyFilters">
                    {{ __('timesheet::reports.apply') }}
                </x-filament::button>
                <x-filament::button type="button" color="gray" wire:click="resetReportFilters">
                    {{ __('timesheet::ui.reset_filters') }}
                </x-filament::button>
            </div>
        </form>
    </x-filament::section>

    @if(config('timesheet.features.dashboard'))
        <x-filament::section>
            <dl class="timesheet-stats">
                @foreach(['total' => $report->totalSeconds, 'external' => $report->externalSeconds(), 'internal' => $report->internalSeconds] as $kind => $seconds)
                    <div>
                        <dt>{{ __('timesheet::reports.'.$kind) }}</dt>
                        <dd class="timesheet-duration">{{ \Mebron\Timesheet\Support\Duration::format($seconds) }}</dd>
                    </div>
                @endforeach
                <div>
                    <dt>{{ __('timesheet::reports.distinct_staff') }}</dt>
                    <dd>{{ $report->distinctStaff }}</dd>
                </div>
            </dl>
        </x-filament::section>
    @endif

    <x-filament::section :heading="__('timesheet::reports.totals')">
        <div class="timesheet-toolbar">
            @foreach(\Mebron\Timesheet\Enums\ReportGrouping::cases() as $option)
                <x-filament::button size="sm" color="gray" :aria-pressed="$grouping === $option->value ? 'true' : 'false'"
                    wire:click="changeGrouping('{{ $option->value }}')">{{ __('timesheet::ui.'.$option->value) }}</x-filament::button>
            @endforeach
            @foreach(\Mebron\Timesheet\Enums\ReportPeriod::cases() as $option)
                <x-filament::button size="sm" color="gray" :aria-pressed="$period === $option->value ? 'true' : 'false'"
                    wire:click="changeBuckets('{{ $option->value }}')">{{ __('timesheet::reports.'.$option->value) }}</x-filament::button>
            @endforeach
        </div>

        <div class="timesheet-report-scroll">
            <table class="timesheet-grid timesheet-duration" aria-label="{{ __('timesheet::reports.totals') }}">
                <thead>
                    <tr>
                        <th scope="col">{{ __('timesheet::ui.'.$grouping) }}</th>
                        <th scope="col">{{ __('timesheet::reports.distinct_staff') }}</th>
                        @foreach($report->bucketSeconds as $date => $seconds)
                            <th scope="col"><time datetime="{{ $date }}">{{ $date }}</time></th>
                        @endforeach
                        <th scope="col">{{ __('timesheet::ui.total') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($groups as $group)
                        <tr wire:key="report-{{ $grouping }}-{{ $group->id }}">
                            <th scope="row">{{ $group->label }}</th>
                            <td>{{ $group->distinctStaff }}</td>
                            @foreach($report->bucketSeconds as $date => $seconds)
                                <td>
                                    @if(isset($group->bucketSeconds[$date]))
                                        <x-filament::button size="sm" color="gray"
                                            wire:click="mountAction('drillDown', {group: {{ $group->id }}, bucket: '{{ $date }}'})">
                                            {{ \Mebron\Timesheet\Support\Duration::format($group->bucketSeconds[$date]) }}
                                        </x-filament::button>
                                    @else
                                        —
                                    @endif
                                </td>
                            @endforeach
                            <td>
                                <x-filament::button size="sm" color="gray" wire:click="mountAction('drillDown', {group: {{ $group->id }}})">
                                    {{ \Mebron\Timesheet\Support\Duration::format($group->totalSeconds) }}
                                </x-filament::button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($report->bucketSeconds) + 3 }}">{{ __('timesheet::ui.no_entries') }}</td></tr>
                    @endforelse
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row">{{ __('timesheet::ui.total') }}</th>
                        <td>{{ $report->distinctStaff }}</td>
                        @foreach($report->bucketSeconds as $seconds)
                            <td>{{ \Mebron\Timesheet\Support\Duration::format($seconds) }}</td>
                        @endforeach
                        <td>{{ \Mebron\Timesheet\Support\Duration::format($report->totalSeconds) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <div class="timesheet-toolbar">
            @if($groupPage > 1)
                <x-filament::button size="sm" color="gray" wire:click="changeGroupPage(-1)">{{ __('timesheet::ui.previous') }}</x-filament::button>
            @endif
            @if($hasMoreGroups)
                <x-filament::button size="sm" color="gray" wire:click="changeGroupPage(1)">{{ __('timesheet::ui.next') }}</x-filament::button>
            @endif
        </div>
    </x-filament::section>
</x-filament-panels::page>
