@pushOnce('styles')
    <link rel="stylesheet" href="{{ \Filament\Support\Facades\FilamentAsset::getStyleHref('timesheet', 'mebron/laravel-timesheet') }}">
@endPushOnce

<x-filament-panels::page>
    @include('timesheet::filament.timer')

    <x-filament::section>
        <dl class="timesheet-stats">
            <div>
                <dt>{{ __('timesheet::ui.today') }}</dt>
                <dd class="timesheet-duration">{{ \Mebron\Timesheet\Support\Duration::format($today->totalSeconds) }}</dd>
            </div>
            <div>
                <dt>{{ __('timesheet::ui.this_week') }}</dt>
                <dd class="timesheet-duration">{{ \Mebron\Timesheet\Support\Duration::format($week->totalSeconds) }}</dd>
            </div>
        </dl>
    </x-filament::section>

    <x-filament::section :heading="__('timesheet::ui.work_log')">
        <div class="timesheet-toolbar">
            <x-filament::button color="gray" size="sm" wire:click="changePeriod('day')" :aria-pressed="$period === 'day' ? 'true' : 'false'">
                {{ __('timesheet::ui.day') }}
            </x-filament::button>
            <x-filament::button color="gray" size="sm" wire:click="changePeriod('week')" :aria-pressed="$period === 'week' ? 'true' : 'false'">
                {{ __('timesheet::ui.week') }}
            </x-filament::button>
            <x-filament::button color="gray" size="sm" wire:click="navigate(-1)">{{ __('timesheet::ui.previous') }}</x-filament::button>
            <x-filament::button color="gray" size="sm" wire:click="navigate(0)">{{ __('timesheet::ui.today') }}</x-filament::button>
            <x-filament::button color="gray" size="sm" wire:click="navigate(1)">{{ __('timesheet::ui.next') }}</x-filament::button>
            <span>{{ $dates[$grid->startDate] }}@if($grid->startDate !== $grid->endDate) – {{ $dates[$grid->endDate] }}@endif</span>
        </div>

        @if($tasks->isEmpty())
            <p>{{ __('timesheet::ui.no_entries') }}</p>
        @else
            <div class="timesheet-grid-scroll">
                <table class="timesheet-grid timesheet-duration" aria-label="{{ __('timesheet::ui.work_log') }}">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('timesheet::ui.task') }}</th>
                            @foreach($dates as $label)
                                <th scope="col">{{ $label }}</th>
                            @endforeach
                            <th scope="col">{{ __('timesheet::ui.total') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($tasks as $task)
                            @php($total = 0)
                            <tr wire:key="work-row-{{ $task->getKey() }}">
                                <th scope="row">
                                    {{ $task->name }}
                                    <span class="timesheet-context">{{ $task->project->client->name }} / {{ $task->project->name }}</span>
                                </th>
                                @foreach($dates as $date => $label)
                                    @php($seconds = $grid->secondsByDateAndTask[$date][$task->getKey()] ?? 0)
                                    @php($total += $seconds)
                                    <td>
                                        @if($seconds > 0)
                                            <x-filament::button color="gray" size="sm"
                                                :aria-label="__('timesheet::ui.cell_description', ['task' => $task->name, 'date' => $label])"
                                                wire:click="mountAction('inspectCell', {task: {{ (int) $task->getKey() }}, date: {{ \Illuminate\Support\Js::from($date) }}})">
                                                {{ \Mebron\Timesheet\Support\Duration::format($seconds) }}
                                            </x-filament::button>
                                        @else
                                            —
                                        @endif
                                    </td>
                                @endforeach
                                <td>{{ \Mebron\Timesheet\Support\Duration::format($total) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <th scope="row">{{ __('timesheet::ui.total') }}</th>
                            @foreach($dates as $date => $label)
                                <td>{{ \Mebron\Timesheet\Support\Duration::format(array_sum($grid->secondsByDateAndTask[$date] ?? [])) }}</td>
                            @endforeach
                            <td>{{ \Mebron\Timesheet\Support\Duration::format($grid->totalSeconds) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <ul class="timesheet-mobile-list">
                <li class="timesheet-toolbar">
                    <strong>{{ __('timesheet::ui.total') }}</strong>
                    <span class="timesheet-duration">{{ \Mebron\Timesheet\Support\Duration::format($grid->totalSeconds) }}</span>
                </li>
                @foreach($dates as $date => $label)
                    @foreach($tasks as $task)
                        @php($seconds = $grid->secondsByDateAndTask[$date][$task->getKey()] ?? 0)
                        @if($seconds > 0)
                            <li wire:key="mobile-{{ $date }}-{{ $task->getKey() }}">
                                <time datetime="{{ $date }}">{{ $label }}</time>
                                <p>{{ $task->name }} <span class="timesheet-context">{{ $task->project->client->name }} / {{ $task->project->name }}</span></p>
                                <x-filament::button color="gray" size="sm"
                                    :aria-label="__('timesheet::ui.cell_description', ['task' => $task->name, 'date' => $label])"
                                    wire:click="mountAction('inspectCell', {task: {{ (int) $task->getKey() }}, date: {{ \Illuminate\Support\Js::from($date) }}})">
                                    {{ \Mebron\Timesheet\Support\Duration::format($seconds) }}
                                </x-filament::button>
                            </li>
                        @endif
                    @endforeach
                @endforeach
            </ul>
        @endif
    </x-filament::section>
</x-filament-panels::page>
