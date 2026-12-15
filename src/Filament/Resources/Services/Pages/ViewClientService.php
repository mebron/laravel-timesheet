<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Services\Pages;

use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Mebron\Timesheet\Enums\Services\CycleStatus;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Filament\Resources\Services\ClientServiceResource;
use Mebron\Timesheet\Filament\Resources\Services\Pages\Concerns\RunsServiceActions;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\CycleDeliverable;
use Mebron\Timesheet\Models\Services\CycleNote;
use Mebron\Timesheet\Models\Services\CycleStage;
use Mebron\Timesheet\Models\Services\ServiceCycle;
use Mebron\Timesheet\Services\ClientServices\LifecycleService;
use Mebron\Timesheet\Services\ClientServices\ServiceQueries;
use Mebron\Timesheet\Services\ClientServices\StageService;

final class ViewClientService extends ViewRecord
{
    use RunsServiceActions;

    protected static string $resource = ClientServiceResource::class;

    /** Per-request memo of the cycle the header actions act on; false when there is none. */
    private ServiceCycle|false|null $currentCycle = null;

    private ?bool $hasActivity = null;

    protected function getHeaderActions(): array
    {
        $t = ClientServiceResource::t(...);
        $reason = fn (): Textarea => Textarea::make('reason')->label($t('reason'))->required()->rows(3)->maxLength(5000);

        return [
            Action::make('reassign')->label($t('reassign'))
                ->visible(fn (): bool => ClientServiceResource::canManage() && $this->isActive())
                ->fillForm(fn (): array => [
                    'assigned_user_id' => (string) $this->service()->getAttribute('assigned_user_id'),
                    'reviewer_user_id' => $this->service()->getAttribute('reviewer_user_id') === null ? null : (string) $this->service()->getAttribute('reviewer_user_id'),
                ])
                ->schema([
                    Select::make('assigned_user_id')->label($t('assignee'))->required()->searchable()
                        ->options(fn (): array => ClientServiceResource::staffOptions()),
                    Select::make('reviewer_user_id')->label($t('reviewer'))->searchable()
                        ->options(fn (): array => ClientServiceResource::staffOptions()),
                ])
                ->action(fn (array $data, Action $action) => $this->runServiceAction($action, fn () => app(LifecycleService::class)->reassign(
                    ClientServiceResource::actor(), $this->serviceId(), (int) $data['assigned_user_id'],
                    filled($data['reviewer_user_id'] ?? null) ? (int) $data['reviewer_user_id'] : null,
                ))),
            Action::make('addStage')->label($t('add_stage'))
                ->visible(fn (): bool => ClientServiceResource::canManage() && $this->cycleIs(CycleStatus::Open))
                ->fillForm(fn (): array => ['after_position' => (string) array_key_last($this->stagePositions())])
                ->schema([
                    TextInput::make('name')->label($t('stage_name'))->required()->maxLength(255),
                    DatePicker::make('planned_date')->label($t('planned_date')),
                    Select::make('after_position')->label($t('after_stage'))->required()->native(false)
                        ->options(fn (): array => $this->stagePositions()),
                ])
                ->action(fn (array $data, Action $action) => $this->runServiceAction($action, fn () => app(StageService::class)->addStage(
                    ClientServiceResource::actor(), $this->cycleId(), (string) $data['name'],
                    filled($data['planned_date'] ?? null) ? CarbonImmutable::parse((string) $data['planned_date'], 'UTC') : null,
                    (int) $data['after_position'],
                ))),
            Action::make('changeDueDate')->label($t('change_due_date'))
                ->visible(fn (): bool => ClientServiceResource::canManage() && $this->cycleIs(CycleStatus::Open))
                ->fillForm(fn (): array => ['date' => $this->cycle()?->getAttribute('due_date')?->toDateString()])
                ->schema([DatePicker::make('date')->label($t('due_date'))->required(), $reason()])
                ->action(fn (array $data, Action $action) => $this->runServiceAction($action, fn () => app(StageService::class)->changeDueDate(
                    ClientServiceResource::actor(), $this->cycleId(),
                    CarbonImmutable::parse((string) $data['date'], 'UTC'), (string) $data['reason'],
                ))),
            Action::make('approveClosure')->label($t('approve_closure'))->color('success')->requiresConfirmation()
                ->visible(fn (): bool => ClientServiceResource::canManage() && $this->cycleIs(CycleStatus::ClosureRequested))
                ->action(fn (Action $action) => $this->runServiceAction($action, fn () => app(LifecycleService::class)
                    ->approveClosure(ClientServiceResource::actor(), $this->cycleId()))),
            Action::make('rejectClosure')->label($t('reject_closure'))->color('warning')
                ->visible(fn (): bool => ClientServiceResource::canManage() && $this->cycleIs(CycleStatus::ClosureRequested))
                ->schema([$reason()])
                ->action(fn (array $data, Action $action) => $this->runServiceAction($action, fn () => app(LifecycleService::class)
                    ->rejectClosure(ClientServiceResource::actor(), $this->cycleId(), (string) $data['reason']))),
            Action::make('discontinue')->label($t('discontinue'))->color('danger')
                ->visible(fn (): bool => ClientServiceResource::canManage() && $this->isActive())
                ->schema([$reason()])
                ->action(fn (array $data, Action $action) => $this->runServiceAction($action, fn () => app(LifecycleService::class)
                    ->discontinue(ClientServiceResource::actor(), $this->serviceId(), (string) $data['reason']))),
            Action::make('delete')->label($t('delete'))->color('danger')->requiresConfirmation()
                ->modalDescription($t('delete_help'))
                ->visible(fn (): bool => ClientServiceResource::canManage() && ! $this->hasActivity())
                ->action(function (Action $action): void {
                    $this->runServiceAction($action, fn () => app(LifecycleService::class)
                        ->delete(ClientServiceResource::actor(), $this->serviceId()));
                    $this->redirect(ClientServiceResource::getUrl('index'));
                }),
        ];
    }

    /** Clears the memos so visibility reflects what an action just changed. */
    protected function refreshAfterServiceAction(): void
    {
        $this->currentCycle = null;
        $this->hasActivity = null;
        $fresh = $this->service()->fresh();

        if ($fresh !== null) {
            $this->record = $fresh;
        }
    }

    private function service(): ClientService
    {
        $record = $this->getRecord();
        abort_unless($record instanceof ClientService, 404);

        return $record;
    }

    private function serviceId(): int
    {
        return (int) $this->service()->getKey();
    }

    private function isActive(): bool
    {
        return $this->service()->getAttribute('status') === ServiceStatus::Active;
    }

    /** The latest cycle still in progress (open or awaiting closure approval). */
    private function cycle(): ?ServiceCycle
    {
        if ($this->currentCycle === null) {
            $this->currentCycle = ServiceCycle::query()->where('client_service_id', $this->serviceId())
                ->whereIn('status', [CycleStatus::Open->value, CycleStatus::ClosureRequested->value])
                ->orderByDesc('period_start')->first() ?? false;
        }

        return $this->currentCycle ?: null;
    }

    private function cycleIs(CycleStatus $status): bool
    {
        return $this->cycle()?->getAttribute('status') === $status;
    }

    private function cycleId(): int
    {
        $cycle = $this->cycle();
        abort_if($cycle === null, 404);

        return (int) $cycle->getKey();
    }

    /** @return array<int, string> position to insert after => label */
    private function stagePositions(): array
    {
        $stages = CycleStage::query()->where('cycle_id', $this->cycleId())->orderBy('position')->get(['name', 'position']);
        $first = (int) ($stages->first()?->getAttribute('position') ?? 1);

        $options = [$first - 1 => ClientServiceResource::t('at_start')];
        foreach ($stages as $stage) {
            $options[(int) $stage->getAttribute('position')] = (string) $stage->getAttribute('name');
        }

        return $options;
    }

    /**
     * A cheap approximation of the delete guard (stage progress, notes, files, logged time);
     * the service re-checks exactly and reports `service_has_activity` otherwise.
     */
    private function hasActivity(): bool
    {
        if ($this->hasActivity === null) {
            $cycleIds = ServiceCycle::query()->where('client_service_id', $this->serviceId())->pluck('id');

            $this->hasActivity = CycleStage::query()->whereIn('cycle_id', $cycleIds)->whereNotNull('actual_date')->exists()
                || CycleNote::query()->whereIn('cycle_id', $cycleIds)->exists()
                || CycleDeliverable::query()->whereIn('cycle_id', $cycleIds)->exists()
                || app(ServiceQueries::class)->hoursLogged($this->service()) > 0;
        }

        return $this->hasActivity;
    }
}
