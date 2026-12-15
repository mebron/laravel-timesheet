<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Pages\Services;

use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Data\Services\ServiceReportFilters;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Enums\Services\ServiceReport;
use Mebron\Timesheet\Exports\Services\ServiceReportDownload;
use Mebron\Timesheet\Filament\Pages\AuthorizedPage;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Services\ClientServices\ServiceAccess;
use Mebron\Timesheet\Services\ClientServices\ServiceReportService;
use Mebron\Timesheet\Services\RoleSettingsService;
use Mebron\Timesheet\Support\HostUser;
use Mebron\Timesheet\Support\Services\OrgToday;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The service dashboard plus the six service reports with filters and exports. */
final class ServiceReportsPage extends AuthorizedPage
{
    private const PER_PAGE = 25;

    protected static ?string $slug = 'timesheet/service-reports';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected string $view = 'timesheet::filament.services.reports';

    #[Locked]
    public string $report = 'compliance_calendar';

    /** @var array<string, mixed> */
    public array $filters = [];

    /** @var array<string, mixed> */
    #[Locked]
    public array $applied = [];

    #[Locked]
    public int $rowPage = 1;

    protected static function capability(): Capability
    {
        return Capability::ServicesReports;
    }

    public static function getNavigationGroup(): string
    {
        return (string) __('timesheet::services.nav_group');
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('timesheet::services.reports.title');
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    public function mount(): void
    {
        $this->actor();
    }

    public function form(Schema $schema): Schema
    {
        $all = (string) __('timesheet::services.reports.all');

        return $schema->statePath('filters')->components([
            Grid::make(['sm' => 2, 'lg' => 3])->schema([
                DatePicker::make('from')->label(__('timesheet::services.reports.from')),
                DatePicker::make('to')->label(__('timesheet::services.reports.to')),
                Select::make('templateId')->label(__('timesheet::services.reports.template'))->placeholder($all)->options(
                    fn (): array => ServiceTemplate::query()->whereNull('archived_at')->where('is_custom', false)
                        ->orderBy('name')->pluck('name', 'id')->all(),
                ),
                Select::make('assignedUserId')->label(__('timesheet::services.reports.staff'))->placeholder($all)->options(
                    fn (): array => $this->staffOptions(),
                ),
                Select::make('clientId')->label(__('timesheet::services.reports.client'))->placeholder($all)->options(
                    fn (): array => Client::query()->whereHas('services')->orderBy('name')->pluck('name', 'id')->all(),
                ),
            ]),
        ]);
    }

    public function changeReport(string $report): void
    {
        $this->actor();
        abort_unless(ServiceReport::tryFrom($report) !== null, 422);
        $this->report = $report;
        $this->rowPage = 1;
    }

    public function applyFilters(): void
    {
        $this->actor();
        $state = $this->getSchema('form')?->getState() ?? $this->filters;

        try {
            ServiceReportFilters::fromArray($this->clean($state));
        } catch (ValidationException $exception) {
            $messages = [];

            foreach ($exception->errors() as $key => $message) {
                $messages['filters.'.$key] = $message;
            }

            throw ValidationException::withMessages($messages);
        }

        $this->applied = $this->clean($state);
        $this->rowPage = 1;
    }

    public function changeRowPage(int $direction): void
    {
        $this->actor();
        abort_unless(in_array($direction, [-1, 1], true), 422);
        $this->rowPage = max(1, $this->rowPage + $direction);
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportXlsx')->label(__('timesheet::services.reports.export_xlsx'))
                ->visible(fn (): bool => self::canAccess())
                ->action(fn (Action $action): ?StreamedResponse => $this->export($action, false)),
            Action::make('exportPdf')->label(__('timesheet::services.reports.export_pdf'))
                ->visible(fn (): bool => self::canAccess())
                ->action(fn (Action $action): ?StreamedResponse => $this->export($action, true)),
        ];
    }

    private function export(Action $action, bool $pdf): ?StreamedResponse
    {
        $actor = $this->actor();
        abort_unless(app(ServiceAccess::class)->canReport($actor), 403);

        try {
            $filters = ServiceReportFilters::fromArray($this->applied);
            $report = ServiceReport::from($this->report);
            $download = app(ServiceReportDownload::class);

            return $pdf ? $download->pdf($actor, $report, $filters) : $download->xlsx($actor, $report, $filters);
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();
            $action->halt();

            return null;
        }
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $actor = $this->actor();
        $service = app(ServiceReportService::class);
        $data = $service->rows($actor, ServiceReport::from($this->report), ServiceReportFilters::fromArray($this->applied));
        $total = count($data['rows']);

        return [
            'dashboard' => $service->dashboard($actor, OrgToday::from(app(Clock::class))),
            'reports' => ServiceReport::cases(),
            'columns' => $data['columns'],
            'rows' => array_slice($data['rows'], ($this->rowPage - 1) * self::PER_PAGE, self::PER_PAGE),
            'hasMore' => $total > $this->rowPage * self::PER_PAGE,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function clean(array $state): array
    {
        return array_filter($state, fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /** @return array<int|string, string> */
    private function staffOptions(): array
    {
        $options = [];

        foreach (app(RoleSettingsService::class)->users()->get() as $user) {
            $options[$user->getKey()] = HostUser::label($user);
        }

        return $options;
    }
}
