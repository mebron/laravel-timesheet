<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Pages\Concerns;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\ApprovalService;
use Mebron\Timesheet\Services\TimesheetSummaryService;

trait SubmitsEntries
{
    public function submitEntryAction(): Action
    {
        return Action::make('submitEntry')->label(__('timesheet::ui.submit'))->requiresConfirmation()
            ->modalSubmitActionLabel((string) __('timesheet::ui.submit'))
            ->modalDescription(__('timesheet::ui.submit_entry_help'))
            ->visible(fn (): bool => config('timesheet.features.approval') === true)
            ->action(fn (array $arguments, Action $action) => $this->submitIds([(int) ($arguments['entry'] ?? 0)], $action));
    }

    public function submitWeekAction(): Action
    {
        return Action::make('submitWeek')->label(__('timesheet::ui.submit_week'))->requiresConfirmation()
            ->modalSubmitActionLabel((string) __('timesheet::ui.submit_week'))
            ->modalDescription(__('timesheet::ui.submit_week_help'))
            ->visible(fn (): bool => config('timesheet.features.approval') === true)
            ->action(function (Action $action): void {
                $actor = $this->actor();
                $week = app(TimesheetSummaryService::class)->weekly($actor, $this->focusDate);
                $keys = TimeEntry::query()->where('user_id', $actor->getAuthIdentifier())
                    ->whereBetween('work_date', [$week->startDate, $week->endDate])
                    ->whereIn('status', [EntryStatus::Draft->value, EntryStatus::Returned->value])
                    ->orderBy('id')->limit(501)->pluck('id')->map(intval(...))->all();

                $this->submitIds(array_values($keys), $action);
            });
    }

    /** @param list<int> $ids */
    private function submitIds(array $ids, Action $action): void
    {
        try {
            app(ApprovalService::class)->submit($this->actor(), $ids);
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();
            $action->halt();
        }
    }
}
