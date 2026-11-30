<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;
use Mebron\Timesheet\Data\ReportFilters;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Enums\ExportFormat;
use Mebron\Timesheet\Enums\ReportGrouping;
use Mebron\Timesheet\Enums\ReportPeriod;
use Mebron\Timesheet\Exports\ReportDownload;
use Mebron\Timesheet\Services\ReportService;
use Mebron\Timesheet\Support\WorkCalendar;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReportsPage extends AuthorizedPage
{
    use WithPagination;

    protected static ?string $slug = 'timesheet/reports';

    protected string $view = 'timesheet::filament.reports';

    /** @var array<string, mixed> */
    public array $filters = [];

    /** @var array<string, mixed> */
    #[Locked]
    public array $applied = [];

    #[Locked]
    public string $grouping = 'client';

    #[Locked]
    public string $period = 'week';

    #[Locked]
    public int $groupPage = 1;

    protected static function capability(): Capability
    {
        return Capability::Reports;
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('timesheet::reports.title');
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    public function mount(): void
    {
        $this->resetReportFilters();
    }

    public function resetReportFilters(): void
    {
        $this->actor();
        $this->resetValidation();
        $today = app(WorkCalendar::class)->today();
        $days = min(29, (int) config('timesheet.export_limits.max_days') - 1);
        $this->applied = ['from' => $today->subDays($days)->toDateString(), 'to' => $today->toDateString()];
        $this->groupPage = 1;
        $this->getSchema('form')?->fill($this->applied);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('filters')->components([
            Grid::make(['sm' => 2, 'lg' => 3])->schema([
                DatePicker::make('from')->label(__('timesheet::ui.from'))->required(),
                DatePicker::make('to')->label(__('timesheet::ui.to'))->required()->afterOrEqual('from'),
                Select::make('status')->label(__('timesheet::ui.status'))->placeholder(__('timesheet::ui.all_statuses'))->options([
                    EntryStatus::Draft->value => __('timesheet::ui.status_draft'),
                    EntryStatus::Submitted->value => __('timesheet::ui.status_submitted'),
                    EntryStatus::Approved->value => __('timesheet::ui.status_approved'),
                    EntryStatus::Returned->value => __('timesheet::ui.status_returned'),
                ]),
            ]),
            Grid::make(['sm' => 2, 'xl' => 4])->schema([
                $this->dimension('client'),
                $this->dimension('employee'),
                $this->dimension('project'),
                $this->dimension('task'),
            ]),
        ]);
    }

    public function applyFilters(): void
    {
        $this->actor();
        $filters = $this->getSchema('form')?->getState() ?? [];
        try {
            ReportFilters::fromInput($filters);
        } catch (ValidationException $exception) {
            $messages = [];
            foreach ($exception->errors() as $key => $message) {
                $messages['filters.'.$key] = $message;
            }

            throw ValidationException::withMessages($messages);
        }

        $this->applied = $filters;
        $this->groupPage = 1;
    }

    public function changeGrouping(string $grouping): void
    {
        $this->actor();
        abort_unless(ReportGrouping::tryFrom($grouping) !== null, 422);
        $this->grouping = $grouping;
        $this->groupPage = 1;
    }

    public function changeBuckets(string $period): void
    {
        $this->actor();
        abort_unless(ReportPeriod::tryFrom($period) !== null, 422);
        $this->period = $period;
    }

    public function changeGroupPage(int $direction): void
    {
        $this->actor();
        abort_unless(in_array($direction, [-1, 1], true), 422);
        $this->groupPage = max(1, $this->groupPage + $direction);
    }

    public function drillDownAction(): Action
    {
        return Action::make('drillDown')->label(__('timesheet::reports.drill_down'))
            ->mountUsing(function (): void {
                $this->resetPage('detailsPage');
                $this->resetPage('breakdownPage');
            })
            ->modalSubmitAction(false)->modalWidth('7xl')
            ->modalContent(function (array $arguments): View {
                $actor = $this->actor();
                $service = app(ReportService::class);
                $grouping = ReportGrouping::from($this->grouping);
                $filters = $this->applied;
                $id = (int) ($arguments['group'] ?? 0);

                if (is_string($arguments['bucket'] ?? null)) {
                    $bucket = app(WorkCalendar::class)->day($arguments['bucket']);
                    $end = ReportPeriod::from($this->period)->end($bucket)->toDateString();
                    $filters['from'] = max((string) $filters['from'], $bucket->toDateString());
                    $filters['to'] = min((string) $filters['to'], $end);
                }

                $filter = ReportFilters::fromInput($filters);

                return view('timesheet::filament.report-details', [
                    'entries' => $service->entries($actor, $filter, $grouping, $id, $this->getPage('detailsPage')),
                    'breakdown' => $service->breakdown($actor, $filter, $grouping, $id, $this->getPage('breakdownPage')),
                ]);
            });
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportXlsx')->label(__('timesheet::reports.export_xlsx'))
                ->visible(fn (): bool => app(ReportService::class)->canExport($this->actor()))
                ->action(fn (Action $action): ?StreamedResponse => $this->export($action, ExportFormat::Xlsx)),
            Action::make('exportPdf')->label(__('timesheet::reports.export_pdf'))
                ->visible(fn (): bool => app(ReportService::class)->canExport($this->actor()))
                ->action(fn (Action $action): ?StreamedResponse => $this->export($action, ExportFormat::Pdf)),
        ];
    }

    private function export(Action $action, ExportFormat $format): ?StreamedResponse
    {
        try {
            return app(ReportDownload::class)->download($this->actor(), ReportFilters::fromInput($this->applied), $format);
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();
            $action->halt();

            return null;
        }
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $report = app(ReportService::class)->summarize(
            $this->actor(),
            ReportFilters::fromInput($this->applied),
            ReportGrouping::from($this->grouping),
            ReportPeriod::from($this->period),
        );

        return [
            'report' => $report,
            'groups' => array_slice($report->groups, ($this->groupPage - 1) * 25, 25),
            'hasMoreGroups' => count($report->groups) > $this->groupPage * 25,
        ];
    }

    private function dimension(string $dimension): Select
    {
        return Select::make($dimension.'_id')->label(__('timesheet::ui.'.$dimension))->searchable()->preload()
            ->placeholder(__('timesheet::ui.all_'.$dimension))
            ->noSearchResultsMessage(__('timesheet::ui.no_filter_matches'))
            ->options(fn (): array => app(ReportService::class)->filterOptions($this->actor(), $dimension))
            ->getSearchResultsUsing(fn (string $search): array => app(ReportService::class)->filterOptions($this->actor(), $dimension, $search))
            ->getOptionLabelUsing(fn (mixed $value): ?string => app(ReportService::class)
                ->filterOptions($this->actor(), $dimension, selected: (int) $value)[(int) $value] ?? null);
    }
}
