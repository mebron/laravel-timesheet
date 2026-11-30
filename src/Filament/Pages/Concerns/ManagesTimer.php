<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Pages\Concerns;

use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Filament\Support\TaskPicker;
use Mebron\Timesheet\Services\TimerService;
use Mebron\Timesheet\Support\RecordingScope;

trait ManagesTimer
{
    public function startTimerAction(): Action
    {
        return Action::make('startTimer')->label(__('timesheet::ui.start_timer'))
            ->modalSubmitActionLabel((string) __('timesheet::ui.start_timer'))
            ->schema([Grid::make(['md' => 3])->schema(TaskPicker::fields($this->actor(...)))])
            ->visible(fn (): bool => config('timesheet.features.timer') === true
                && app(TimerService::class)->restore($this->actor()) === null)
            ->action(function (array $data, Action $action): void {
                $actor = $this->actor();
                app(RecordingScope::class)->authorize($actor, 'timer');

                try {
                    $this->validateAction(fn () => app(TimerService::class)->start($actor, TaskPicker::resolve($actor, $data)));
                } catch (DomainException $exception) {
                    $this->timerError($action, $exception);
                }
            });
    }

    public function stopTimerAction(): Action
    {
        return Action::make('stopTimer')->label(__('timesheet::ui.stop_timer'))
            ->action(function (array $arguments, Action $action): void {
                try {
                    $session = app(TimerService::class)->stop($this->actor(), (string) ($arguments['operation'] ?? ''));
                    $this->replaceMountedAction('finalizeTimer', ['operation' => $session->getAttribute('operation_id')]);
                } catch (DomainException $exception) {
                    $this->timerError($action, $exception);
                }
            });
    }

    public function finalizeTimerAction(): Action
    {
        return Action::make('finalizeTimer')->label(__('timesheet::ui.save_timer'))
            ->modalWidth('lg')
            ->modalSubmitActionLabel((string) __('timesheet::ui.save_timer'))
            ->successNotificationTitle(__('timesheet::ui.entry_saved'))
            ->schema([Textarea::make('activity_note')->label(__('timesheet::ui.activity'))->rows(4)
                ->placeholder(__('timesheet::ui.activity_prompt'))->required()->maxLength(4000)])
            ->action(function (array $data, array $arguments, Action $action): void {
                try {
                    app(TimerService::class)->finalize(
                        $this->actor(), (string) $data['activity_note'], (string) ($arguments['operation'] ?? ''),
                    );
                } catch (ValidationException $exception) {
                    if (isset($exception->errors()['activity_note'])) {
                        $this->validateAction(fn () => throw $exception);
                    }

                    Notification::make()->danger()->title($exception->getMessage())->send();
                    $action->halt();
                } catch (DomainException $exception) {
                    $this->timerError($action, $exception);
                }
            });
    }

    public function discardTimerAction(): Action
    {
        return Action::make('discardTimer')->label(__('timesheet::ui.discard_timer'))->color('danger')
            ->modalWidth('lg')
            ->modalDescription(__('timesheet::ui.discard_timer_help'))
            ->modalSubmitActionLabel((string) __('timesheet::ui.discard_timer'))
            ->successNotificationTitle(__('timesheet::ui.timer_discarded'))
            ->schema([Textarea::make('reason')->label(__('timesheet::ui.reason'))->rows(3)->required()->maxLength(1000)])
            ->requiresConfirmation()
            ->action(function (array $data, array $arguments, Action $action): void {
                try {
                    $this->validateAction(fn () => app(TimerService::class)->discard(
                        $this->actor(), (string) $data['reason'], (string) ($arguments['operation'] ?? ''),
                    ));
                } catch (DomainException $exception) {
                    $this->timerError($action, $exception);
                }
            });
    }

    private function timerError(Action $action, DomainException $exception): void
    {
        Notification::make()->danger()->title($exception->getMessage())->send();
        $action->halt();
    }
}
