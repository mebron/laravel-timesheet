<ul>
    @forelse($entries as $entry)
        <li class="timesheet-entry" wire:key="entry-{{ $entry->getKey() }}">
            <p class="timesheet-duration">{{ \Mebron\Timesheet\Support\Duration::format($entry->duration_seconds) }} · {{ __('timesheet::ui.status_'.$entry->status->value) }}</p>
            <p class="timesheet-note">{{ $entry->activity_note }}</p>
            @if(config('timesheet.features.approval') && $entry->returned_reason)
                <p>{{ __('timesheet::ui.reason') }}: {{ $entry->returned_reason }}</p>
            @endif
            @if(config('timesheet.features.approval') && in_array($entry->status, [\Mebron\Timesheet\Enums\EntryStatus::Draft, \Mebron\Timesheet\Enums\EntryStatus::Returned], true))
                <x-filament::button size="sm" color="gray" wire:click="mountAction('submitEntry', {entry: {{ (int) $entry->getKey() }}})">
                    {{ __('timesheet::ui.submit') }}
                </x-filament::button>
            @endif

            @if(config('timesheet.features.manual') && $entry->entry_type === \Mebron\Timesheet\Enums\EntryType::Manual)
                @if($policy->update($actor, $entry))
                    <x-filament::button size="sm" color="gray" wire:click="mountAction('editManual', {entry: {{ (int) $entry->getKey() }}})">
                        {{ __('timesheet::ui.edit_time') }}
                    </x-filament::button>
                @endif
                @if($policy->delete($actor, $entry))
                    <x-filament::button size="sm" color="danger" wire:click="mountAction('deleteManual', {entry: {{ (int) $entry->getKey() }}})">
                        {{ __('timesheet::ui.delete_time') }}
                    </x-filament::button>
                @endif
            @endif
        </li>
    @empty
        <li>{{ __('timesheet::ui.no_entries') }}</li>
    @endforelse
</ul>
<div class="timesheet-toolbar">
    @if(!$entries->onFirstPage())
        <x-filament::button size="sm" color="gray" wire:click="previousPage('cellPage')">{{ __('timesheet::ui.previous') }}</x-filament::button>
    @endif
    @if($entries->hasMorePages())
        <x-filament::button size="sm" color="gray" wire:click="nextPage('cellPage')">{{ __('timesheet::ui.next') }}</x-filament::button>
    @endif
</div>
