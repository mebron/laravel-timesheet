<x-filament-panels::page>
    <x-filament::section :heading="__('timesheet::ui.role_filters')">
        <form wire:submit="save">
            {{ $this->form }}
            <div class="fi-ac">
                <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ __('timesheet::ui.save_changes') }}
                </x-filament::button>
            </div>
        </form>
    </x-filament::section>
</x-filament-panels::page>
