@pushOnce('styles')
    <link rel="stylesheet" href="{{ \Filament\Support\Facades\FilamentAsset::getStyleHref('timesheet', 'mebron/laravel-timesheet') }}">
@endPushOnce

@php($t = fn (string $key, array $replace = []) => (string) __('timesheet::services.work.'.$key, $replace))
<x-filament-panels::page>
    <x-filament::section :heading="$t('my_work')">
        @if ($rows === [])
            <p class="timesheet-muted">{{ $t('my_work_empty') }}</p>
        @else
            <div class="timesheet-table-scroll">
                <table class="timesheet-table">
                    <thead>
                        <tr>
                            <th>{{ $t('client') }}</th>
                            <th>{{ $t('service') }}</th>
                            <th>{{ $t('period') }}</th>
                            <th>{{ $t('due_date') }}</th>
                            <th>{{ $t('next_stage') }}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr wire:key="cycle-{{ $row['id'] }}" class="timesheet-row-link" onclick="window.location = @js($row['url'])">
                                <td>{{ $row['client'] }}</td>
                                <td>
                                    <a href="{{ $row['url'] }}" class="timesheet-link">{{ $row['service'] }}</a>
                                </td>
                                <td>{{ $row['period'] }}</td>
                                <td>{{ $row['due'] }}</td>
                                <td>{{ $row['next'] ?? $t('all_done') }}</td>
                                <td>
                                    @if ($row['flagged'])
                                        <x-filament::badge color="danger">{{ $t('flagged') }}</x-filament::badge>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    @if ($reminders !== [])
        <x-filament::section :heading="$t('reminders')">
            <ul>
                @foreach ($reminders as $reminder)
                    <li wire:key="reminder-{{ $reminder['id'] }}" class="timesheet-row timesheet-row-split">
                        <div>
                            @if ($reminder['url'])
                                <a href="{{ $reminder['url'] }}" class="timesheet-link">{{ $reminder['title'] }}</a>
                            @else
                                <span class="timesheet-strong">{{ $reminder['title'] }}</span>
                            @endif
                            <p class="timesheet-muted">{{ $reminder['body'] }}</p>
                        </div>
                        @if ($reminder['snoozed_until'])
                            <span class="timesheet-muted">{{ $t('snoozed_until', ['date' => $reminder['snoozed_until']]) }}</span>
                        @else
                            <div class="timesheet-actions">
                                @foreach ($this->snoozeOptions() as $days)
                                    <x-filament::button size="sm" color="gray" wire:click="snooze('{{ $reminder['id'] }}', {{ $days }})">
                                        {{ $t('snooze_'.$days) }}
                                    </x-filament::button>
                                @endforeach
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif
</x-filament-panels::page>
