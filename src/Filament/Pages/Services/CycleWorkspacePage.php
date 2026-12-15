<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Pages\Services;

use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Panel;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Mebron\Timesheet\Contracts\Clock;
use Mebron\Timesheet\Contracts\Services\DeliverablePublisher;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\DelayReason;
use Mebron\Timesheet\Enums\Services\DeliverableKind;
use Mebron\Timesheet\Enums\Services\StageStatus;
use Mebron\Timesheet\Filament\Pages\AuthorizedPage;
use Mebron\Timesheet\Filament\Resources\Services\ClientServiceResource;
use Mebron\Timesheet\Filament\Resources\Services\Pages\Concerns\RunsServiceActions;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\DocumentRequest;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\CycleContentService;
use Mebron\Timesheet\Services\ClientServices\LifecycleService;
use Mebron\Timesheet\Services\ClientServices\ServiceAccess;
use Mebron\Timesheet\Services\ClientServices\StageService;
use Mebron\Timesheet\Support\Services\DelayEvaluator;
use Mebron\Timesheet\Support\Services\OrgToday;

/**
 * Where staff work one cycle: record stage progress, notes, documents and files, and request closure.
 * Setting dates (planned dates, extra stages) is an admin task, so those actions are shown to managers only.
 */
final class CycleWorkspacePage extends AuthorizedPage
{
    use RunsServiceActions;

    protected static ?string $slug = 'timesheet/work';

    protected string $view = 'timesheet::filament.services.cycle-workspace';

    #[Locked]
    public int $cycleId = 0;

    protected static function capability(): Capability
    {
        return Capability::ServicesWork;
    }

    /** @return list<Capability> */
    protected static function capabilities(): array
    {
        return [Capability::ServicesWork, Capability::ServicesManage];
    }

    public static function getRoutePath(Panel $panel): string
    {
        return '/'.self::getSlug($panel).'/{cycle}';
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function getNavigationGroup(): string
    {
        return (string) __('timesheet::services.nav_group');
    }

    public function mount(int|string $cycle): void
    {
        $actor = $this->actor();
        $model = ServiceCycle::query()->with('service.client')->find((int) $cycle);
        abort_if($model === null || $model->service === null, 404);
        abort_unless(app(ServiceAccess::class)->worksOn($actor, $model->service), 403);
        $this->cycleId = (int) $model->getKey();
    }

    public function getTitle(): string
    {
        // Permission plugins such as Shield build page labels from unmounted instances: no cycle yet.
        if ($this->cycleId === 0) {
            return (string) __('timesheet::services.work.workspace');
        }

        $cycle = $this->cycle();

        return trim((string) $cycle->service?->getAttribute('name').' - '.(string) $cycle->getAttribute('period_label'), ' -');
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $cycle = $this->cycle();
        $cycle->load(['stages', 'notes.author', 'documentRequests', 'deliverables']);
        $today = OrgToday::from(app(Clock::class));
        $publisher = app(DeliverablePublisher::class);

        return [
            'cycle' => $cycle,
            'client' => (string) $cycle->service?->client?->getAttribute('name'),
            'flagged' => $cycle->isFlagged($today),
            'isOpen' => $this->isOpen(),
            'closurePending' => $cycle->getAttribute('status') === CycleStatus::ClosureRequested,
            'canManage' => $this->canManage(),
            'files' => $cycle->deliverables->map(fn ($file): array => [
                'label' => (string) $file->getAttribute('label'),
                'kind' => ClientServiceResource::t($file->getAttribute('kind')->value, 'work'),
                'url' => $publisher->url((string) $file->getAttribute('host_reference')),
            ])->all(),
        ];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        $t = fn (string $key): string => ClientServiceResource::t($key, 'work');

        return [
            Action::make('addNote')->label($t('add_note'))
                ->visible(fn (): bool => $this->isOpen() || $this->cycle()->getAttribute('status') === CycleStatus::ClosureRequested)
                ->schema([
                    Textarea::make('body')->label($t('note'))->required()->rows(4)->maxLength(5000),
                    TextInput::make('filing_reference')->label($t('filing_reference'))->maxLength(255),
                    Toggle::make('share_with_client')->label($t('share_with_client')),
                ])
                ->action(fn (array $data, Action $action) => $this->runServiceAction($action, fn () => app(CycleContentService::class)->addNote(
                    $this->actor(), $this->cycleId, (string) $data['body'],
                    filled($data['filing_reference'] ?? null) ? (string) $data['filing_reference'] : null,
                    (bool) ($data['share_with_client'] ?? false),
                ))),
            Action::make('requestDocuments')->label($t('request_documents'))
                ->visible(fn (): bool => $this->isOpen())
                ->schema([
                    Repeater::make('items')->label($t('documents'))->minItems(1)->defaultItems(1)->required()
                        ->schema([
                            Select::make('document_type')->label($t('document_type'))->required()->native(false)
                                ->options(fn (): array => app(DocumentStore::class)->types()),
                            TextInput::make('label')->label($t('label'))->required()->maxLength(255),
                        ])->columns(2),
                ])
                ->action(fn (array $data, Action $action) => $this->runServiceAction($action, fn () => app(CycleContentService::class)->requestDocuments(
                    $this->actor(), $this->cycleId,
                    array_values(array_map(fn (array $item): array => [
                        'document_type' => (string) ($item['document_type'] ?? ''),
                        'label' => (string) ($item['label'] ?? ''),
                    ], (array) $data['items'])),
                ))),
            Action::make('uploadFile')->label($t('upload_file'))
                ->visible(fn (): bool => $this->isOpen())
                ->schema([
                    Select::make('kind')->label($t('kind'))->required()->native(false)->default(DeliverableKind::WorkingFile->value)
                        ->options(collect(DeliverableKind::cases())->mapWithKeys(fn (DeliverableKind $kind): array => [$kind->value => $t($kind->value)])->all()),
                    TextInput::make('label')->label($t('label'))->required()->maxLength(255),
                    FileUpload::make('file')->label($t('file'))->required()->storeFiles(false),
                ])
                ->action(fn (array $data, Action $action) => $this->runServiceAction($action, fn () => app(CycleContentService::class)->uploadFile(
                    $this->actor(), $this->cycleId, DeliverableKind::from((string) $data['kind']), (string) $data['label'], $this->uploadedFile($data['file'] ?? null),
                ))),
            Action::make('addStage')->label($t('add_stage'))
                ->visible(fn (): bool => $this->canManage() && $this->isOpen())
                ->fillForm(fn (): array => ['after_position' => (string) array_key_last($this->stagePositions())])
                ->schema([
                    TextInput::make('name')->label($t('stage_name'))->required()->maxLength(255),
                    DatePicker::make('planned_date')->label($t('planned')),
                    Select::make('after_position')->label($t('after_stage'))->required()->native(false)
                        ->options(fn (): array => $this->stagePositions()),
                ])
                ->action(fn (array $data, Action $action) => $this->runServiceAction($action, fn () => app(StageService::class)->addStage(
                    $this->actor(), $this->cycleId, (string) $data['name'],
                    filled($data['planned_date'] ?? null) ? CarbonImmutable::parse((string) $data['planned_date'], 'UTC') : null,
                    (int) $data['after_position'],
                ))),
            Action::make('requestClosure')->label($t('request_closure'))->color('success')->requiresConfirmation()
                ->modalDescription($t('request_closure_help'))
                ->visible(fn (): bool => $this->isOpen())
                ->action(fn (Action $action) => $this->runServiceAction($action, fn () => app(LifecycleService::class)
                    ->requestClosure($this->actor(), $this->cycleId))),
        ];
    }

    /** Mounted from a stage row with the stage id as the `stage` argument. */
    public function updateStageAction(): Action
    {
        $t = fn (string $key): string => ClientServiceResource::t($key, 'work');
        $delayed = fn (Get $get): bool => $this->wouldBeDelayed($get('actual_date'));

        return Action::make('updateStage')->label($t('update_stage'))->modalHeading($t('update_stage'))
            ->visible(fn (): bool => $this->isOpen())
            ->fillForm(function (): array {
                $stage = $this->mountedStage();

                return [
                    'status' => $stage->getAttribute('status') === StageStatus::Delayed ? StageStatus::InProgress->value : $stage->getAttribute('status')->value,
                    'actual_date' => $stage->getAttribute('actual_date')?->toDateString(),
                    'delay_reason' => $stage->getAttribute('delay_reason')?->value,
                    'delay_explanation' => $stage->getAttribute('delay_explanation'),
                ];
            })
            ->schema([
                Select::make('status')->label($t('status'))->required()->native(false)
                    ->options(collect([StageStatus::Pending, StageStatus::InProgress, StageStatus::Done])
                        ->mapWithKeys(fn (StageStatus $status): array => [$status->value => $t($status->value)])->all()),
                DatePicker::make('actual_date')->label($t('actual_date'))->live()->maxDate(fn (): CarbonImmutable => OrgToday::from(app(Clock::class))),
                Select::make('delay_reason')->label($t('delay_reason'))->native(false)
                    ->options(collect(DelayReason::cases())->mapWithKeys(fn (DelayReason $reason): array => [$reason->value => ClientServiceResource::enumLabel($reason)])->all())
                    ->visible($delayed)->required($delayed),
                Textarea::make('delay_explanation')->label($t('delay_explanation'))->rows(3)->maxLength(5000)
                    ->visible($delayed)->required($delayed)->minLength(10),
            ])
            ->action(fn (array $data, Action $action) => $this->runServiceAction($action, fn () => app(StageService::class)->update(
                $this->actor(), (int) $this->mountedStage()->getKey(), StageStatus::from((string) $data['status']),
                filled($data['actual_date'] ?? null) ? CarbonImmutable::parse((string) $data['actual_date'], 'UTC') : null,
                filled($data['delay_reason'] ?? null) ? DelayReason::from((string) $data['delay_reason']) : null,
                filled($data['delay_explanation'] ?? null) ? (string) $data['delay_explanation'] : null,
            ), ['actual_date' => 'actual_date', 'delay_reason' => 'delay_reason', 'delay_explanation' => 'delay_explanation']));
    }

    /** Admin only: setting dates is not a staff task. */
    public function changePlannedDateAction(): Action
    {
        $t = fn (string $key): string => ClientServiceResource::t($key, 'work');

        return Action::make('changePlannedDate')->label($t('change_planned_date'))
            ->visible(fn (): bool => $this->canManage() && $this->isOpen())
            ->fillForm(fn (): array => ['date' => $this->mountedStage()->getAttribute('planned_date')?->toDateString()])
            ->schema([
                DatePicker::make('date')->label($t('new_date'))->required(),
                Textarea::make('reason')->label($t('reason'))->required()->rows(3)->maxLength(5000),
            ])
            ->action(fn (array $data, Action $action) => $this->runServiceAction($action, fn () => app(StageService::class)->changePlannedDate(
                $this->actor(), (int) $this->mountedStage()->getKey(),
                CarbonImmutable::parse((string) $data['date'], 'UTC'), (string) $data['reason'],
            )));
    }

    /** Mounted from a requested document row with the request id as the `request` argument. */
    public function receiveDocumentAction(): Action
    {
        $t = fn (string $key): string => ClientServiceResource::t($key, 'work');

        return Action::make('receiveDocument')->label($t('receive_document'))
            ->visible(fn (): bool => $this->isOpen())
            ->schema([
                FileUpload::make('file')->label($t('file'))->required()->storeFiles(false),
                DatePicker::make('expires_on')->label($t('expires_on')),
            ])
            ->action(fn (array $data, Action $action) => $this->runServiceAction($action, fn () => app(CycleContentService::class)->receiveDocument(
                $this->actor(), (int) $this->mountedRequest()->getKey(), $this->uploadedFile($data['file'] ?? null),
                filled($data['expires_on'] ?? null) ? CarbonImmutable::parse((string) $data['expires_on'], 'UTC') : null,
            )));
    }

    public function waiveDocumentAction(): Action
    {
        $t = fn (string $key): string => ClientServiceResource::t($key, 'work');

        return Action::make('waiveDocument')->label($t('waive_document'))->color('gray')
            ->visible(fn (): bool => $this->isOpen())
            ->schema([Textarea::make('reason')->label($t('reason'))->required()->rows(3)->maxLength(5000)])
            ->action(fn (array $data, Action $action) => $this->runServiceAction($action, fn () => app(CycleContentService::class)
                ->waiveDocument($this->actor(), (int) $this->mountedRequest()->getKey(), (string) $data['reason'])));
    }

    protected function refreshAfterServiceAction(): void
    {
        // The view data is rebuilt from the database on every render, so there is nothing to clear.
    }

    private function cycle(): ServiceCycle
    {
        $cycle = ServiceCycle::query()->with('service.client')->find($this->cycleId);
        abort_if($cycle === null, 404);

        return $cycle;
    }

    private function isOpen(): bool
    {
        return $this->cycle()->getAttribute('status') === CycleStatus::Open;
    }

    private function canManage(): bool
    {
        $actor = Filament::auth()->user();

        return $actor instanceof Authenticatable && app(ServiceAccess::class)->canManage($actor);
    }

    private function mountedStage(): CycleStage
    {
        $id = $this->getMountedAction()?->getArguments()['stage'] ?? null;
        $stage = is_numeric($id) ? CycleStage::query()->where('cycle_id', $this->cycleId)->find((int) $id) : null;
        abort_if($stage === null, 404);

        return $stage;
    }

    private function mountedRequest(): DocumentRequest
    {
        $id = $this->getMountedAction()?->getArguments()['request'] ?? null;
        $request = is_numeric($id) ? DocumentRequest::query()->where('cycle_id', $this->cycleId)->find((int) $id) : null;
        abort_if($request === null, 404);

        return $request;
    }

    /** The same rule the service enforces, so the reason fields appear exactly when it will demand them. */
    private function wouldBeDelayed(mixed $actualDate): bool
    {
        $actual = filled($actualDate) ? CarbonImmutable::parse((string) $actualDate, 'UTC') : null;

        return (new DelayEvaluator)->isDelayed(
            $this->mountedStage()->getAttribute('planned_date'), $actual, OrgToday::from(app(Clock::class)),
        );
    }

    /** @return array<int, string> position to insert after => label */
    private function stagePositions(): array
    {
        $stages = CycleStage::query()->where('cycle_id', $this->cycleId)->orderBy('position')->get(['name', 'position']);
        $options = [((int) ($stages->first()?->getAttribute('position') ?? 1)) - 1 => ClientServiceResource::t('at_start', 'work')];

        foreach ($stages as $stage) {
            $options[(int) $stage->getAttribute('position')] = (string) $stage->getAttribute('name');
        }

        return $options;
    }

    /** Converts the Livewire temporary upload (single or list) into a plain uploaded file for the service. */
    private function uploadedFile(mixed $state): UploadedFile
    {
        $file = is_array($state) ? reset($state) : $state;

        if ($file instanceof TemporaryUploadedFile) {
            return new UploadedFile((string) $file->getRealPath(), $file->getClientOriginalName(), $file->getMimeType(), null, true);
        }

        abort_unless($file instanceof UploadedFile, 422);

        return $file;
    }
}
