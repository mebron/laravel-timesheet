@if($timer)
    @php($operation = $timer->operation_id)
    <x-filament::section :heading="__('timesheet::ui.current_timer')">
        <div wire:key="timer-{{ $operation }}-{{ $timer->state->value }}">
            <p>{{ $timer->task->project->client->name }} / {{ $timer->task->project->name }} / {{ $timer->task->name }}</p>
            @if($timer->state === \Mebron\Timesheet\Enums\TimerState::Running)
                <div x-data="{
                    elapsed: @js($elapsed),
                    base: @js($elapsed),
                    started: 0,
                    interval: null,
                    init() {
                        this.started = performance.now()
                        this.interval = setInterval(() => this.elapsed = this.base + Math.floor((performance.now() - this.started) / 1000), 1000)
                    },
                    destroy() { clearInterval(this.interval) },
                    get display() {
                        return [Math.floor(this.elapsed / 3600), Math.floor(this.elapsed / 60) % 60, this.elapsed % 60]
                            .map(value => String(value).padStart(2, '0')).join(':')
                    }
                }">
                    <p role="timer" aria-live="off" x-text="display">{{ \Mebron\Timesheet\Support\Duration::format($elapsed) }}</p>
                    <p x-cloak x-show="elapsed >= 86400">{{ __('timesheet::ui.long_timer') }}</p>
                </div>
                <x-filament::button wire:click="mountAction('stopTimer', {operation: {{ \Illuminate\Support\Js::from($operation) }}})">
                    {{ __('timesheet::ui.stop_timer') }}
                </x-filament::button>
            @else
                <p>{{ __('timesheet::ui.pending_note') }} · {{ \Mebron\Timesheet\Support\Duration::format($elapsed) }}</p>
                <x-filament::button wire:click="mountAction('finalizeTimer', {operation: {{ \Illuminate\Support\Js::from($operation) }}})">
                    {{ __('timesheet::ui.save_timer') }}
                </x-filament::button>
            @endif

            <x-filament::button color="danger" wire:click="mountAction('discardTimer', {operation: {{ \Illuminate\Support\Js::from($operation) }}})">
                {{ __('timesheet::ui.discard_timer') }}
            </x-filament::button>
        </div>
    </x-filament::section>
@endif
