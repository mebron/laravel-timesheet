<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Pages;

use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Filament\Pages\Concerns\ManagesManualEntries;
use Mebron\Timesheet\Filament\Pages\Concerns\ManagesTimer;
use Mebron\Timesheet\Filament\Pages\Concerns\SubmitsEntries;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Policies\TimeEntryPolicy;
use Mebron\Timesheet\Services\TimerService;
use Mebron\Timesheet\Services\TimesheetSummaryService;
use Mebron\Timesheet\Support\WorkCalendar;

final class TimesheetPage extends AuthorizedPage
{
    use ManagesManualEntries;
    use ManagesTimer;
    use SubmitsEntries;
    use WithPagination;

    protected static ?string $slug = 'timesheet';

    protected string $view = 'timesheet::filament.timesheet';

    #[Locked]
    public ?string $focusDate = null;

    #[Locked]
    public string $period = 'week';

    protected static function capability(): Capability
    {
        return Capability::Record;
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('timesheet::ui.timesheet');
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [$this->startTimerAction(), $this->createManualAction(), $this->submitWeekAction()];
    }

    public function changePeriod(string $period): void
    {
        $this->actor();
        abort_unless(in_array($period, ['day', 'week'], true), 422);
        $this->period = $period;
    }

    public function navigate(int $direction): void
    {
        $this->actor();
        abort_unless(in_array($direction, [-1, 0, 1], true), 422);
        $calendar = app(WorkCalendar::class);
        $focus = $this->focusDate === null ? $calendar->today() : $calendar->day($this->focusDate);
        $this->focusDate = $direction === 0 ? null
            : $focus->addDays($direction * ($this->period === 'week' ? 7 : 1))->toDateString();
    }

    public function inspectCellAction(): Action
    {
        return Action::make('inspectCell')->label(__('timesheet::ui.entries'))
            ->mountUsing(fn () => $this->resetPage('cellPage'))
            ->modalSubmitAction(false)
            ->registerModalActions([$this->editManualAction(), $this->deleteManualAction(), $this->submitEntryAction()])
            ->modalContent(function (array $arguments): View {
                $actor = $this->actor();
                $workDate = app(WorkCalendar::class)->day((string) ($arguments['date'] ?? ''))->toDateString();
                $entries = TimeEntry::query()->where('user_id', $actor->getAuthIdentifier())
                    ->where('work_date', $workDate)->where('task_id', (int) ($arguments['task'] ?? 0))
                    ->orderBy('id')->simplePaginate(20, pageName: 'cellPage');
                $policy = app(TimeEntryPolicy::class);

                return view('timesheet::filament.entries', ['entries' => $entries, 'actor' => $actor, 'policy' => $policy]);
            });
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $actor = $this->actor();
        $summary = app(TimesheetSummaryService::class);
        $today = $summary->daily($actor);
        $week = $summary->weekly($actor, $today->startDate);
        $grid = match (true) {
            $this->focusDate === null => $this->period === 'week' ? $week : $today,
            $this->period === 'week' => $summary->weekly($actor, $this->focusDate),
            default => $summary->daily($actor, $this->focusDate),
        };
        $calendar = app(WorkCalendar::class);
        $dates = [];
        for ($date = $calendar->day($grid->startDate); $date->toDateString() <= $grid->endDate; $date = $date->addDay()) {
            $dates[$date->toDateString()] = $date->settings(['locale' => app()->getLocale()])->translatedFormat('D, M j');
        }
        $ids = [];
        foreach ($grid->secondsByDateAndTask as $cells) {
            foreach (array_keys($cells) as $id) {
                $ids[$id] = $id;
            }
        }
        $tasks = Task::query()->whereKey(array_values($ids))->with('project.client')->orderBy('name')->get();
        $timer = config('timesheet.features.timer') === true ? app(TimerService::class)->restore($actor) : null;
        $start = $timer?->getAttribute('started_at');
        $end = $timer?->getAttribute('stopped_at') ?? app(Clock::class)->now();

        return [
            'today' => $today,
            'week' => $week,
            'grid' => $grid,
            'dates' => $dates,
            'tasks' => $tasks,
            'timer' => $timer,
            'elapsed' => $start instanceof CarbonImmutable && $end instanceof CarbonImmutable
                ? max(0, $end->getTimestamp() - $start->getTimestamp()) : 0,
        ];
    }
}
