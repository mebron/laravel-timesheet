@php($t = fn (string $key, array $replace = []) => (string) __('timesheet::services.work.'.$key, $replace))
<x-filament-panels::page>
    <x-filament::section :heading="$t('my_work')">
        @if ($rows === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $t('my_work_empty') }}</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-start text-sm">
                    <thead class="text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="px-3 py-2 text-start">{{ $t('client') }}</th>
                            <th class="px-3 py-2 text-start">{{ $t('service') }}</th>
                            <th class="px-3 py-2 text-start">{{ $t('period') }}</th>
                            <th class="px-3 py-2 text-start">{{ $t('due_date') }}</th>
                            <th class="px-3 py-2 text-start">{{ $t('next_stage') }}</th>
                            <th class="px-3 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr wire:key="cycle-{{ $row['id'] }}" class="cursor-pointer border-t border-gray-200 hover:bg-gray-50 dark:border-white/10 dark:hover:bg-white/5" onclick="window.location = @js($row['url'])">
                                <td class="px-3 py-2">{{ $row['client'] }}</td>
                                <td class="px-3 py-2">
                                    <a href="{{ $row['url'] }}" class="font-medium text-primary-600 dark:text-primary-400">{{ $row['service'] }}</a>
                                </td>
                                <td class="px-3 py-2">{{ $row['period'] }}</td>
                                <td class="px-3 py-2">{{ $row['due'] }}</td>
                                <td class="px-3 py-2">{{ $row['next'] ?? $t('all_done') }}</td>
                                <td class="px-3 py-2">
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
            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($reminders as $reminder)
                    <li wire:key="reminder-{{ $reminder['id'] }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                        <div>
                            @if ($reminder['url'])
                                <a href="{{ $reminder['url'] }}" class="font-medium text-primary-600 dark:text-primary-400">{{ $reminder['title'] }}</a>
                            @else
                                <span class="font-medium">{{ $reminder['title'] }}</span>
                            @endif
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $reminder['body'] }}</p>
                        </div>
                        @if ($reminder['snoozed_until'])
                            <span class="text-sm text-gray-500 dark:text-gray-400">{{ $t('snoozed_until', ['date' => $reminder['snoozed_until']]) }}</span>
                        @else
                            <div class="flex gap-2">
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
