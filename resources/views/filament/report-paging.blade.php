<div class="timesheet-toolbar">
    @if(!$pager->onFirstPage())
        <x-filament::button color="gray" size="sm" wire:click="previousPage('{{ $name }}')">{{ __('timesheet::ui.previous') }}</x-filament::button>
    @endif
    @if($pager->hasMorePages())
        <x-filament::button color="gray" size="sm" wire:click="nextPage('{{ $name }}')">{{ __('timesheet::ui.next') }}</x-filament::button>
    @endif
</div>
