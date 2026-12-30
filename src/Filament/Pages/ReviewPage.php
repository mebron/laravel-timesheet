<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Pages;

use Filament\Actions\BulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Enums\ApprovalTransition;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Enums\EntryStatus;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Services\ApprovalService;
use Mebron\Timesheet\Services\TimesheetAccess;
use Mebron\Timesheet\Support\Duration;
use Mebron\Timesheet\Support\HostUser;

final class ReviewPage extends AuthorizedPage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'timesheet/review';

    protected string $view = 'timesheet::filament.review';

    protected static function capability(): Capability
    {
        return Capability::Approve;
    }

    /** @return list<Capability> */
    protected static function capabilities(): array
    {
        return [Capability::Approve, Capability::Reopen];
    }

    public static function canAccess(): bool
    {
        return config('timesheet.features.approval') === true && parent::canAccess();
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('timesheet::ui.review');
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    public function table(Table $table): Table
    {
        $actor = $this->actor();
        $access = app(TimesheetAccess::class);
        $canApprove = $access->allows($actor, Capability::Approve);

        return $table->query(fn () => $access->reviewEntries($this->actor(), $canApprove ? Capability::Approve : Capability::Reopen)
            ->whereIn('status', $canApprove ? [EntryStatus::Submitted->value, EntryStatus::Approved->value] : [EntryStatus::Approved->value])
            // Nobody can approve or return their own time, so it never waits for them here.
            ->whereNot(fn (Builder $own) => $own->where('user_id', $this->actor()->getAuthIdentifier())->where('status', EntryStatus::Submitted->value))
            ->with('user'))
            ->columns([
                TextColumn::make('work_date')->label(__('timesheet::ui.work_date'))->date()->sortable(),
                TextColumn::make('user_id')->label(__('timesheet::ui.employee'))
                    ->formatStateUsing(fn (TimeEntry $record): string => $record->user === null ? '#'.$record->getAttribute('user_id') : HostUser::label($record->user)),
                TextColumn::make('task.project.name')->label(__('timesheet::ui.project')),
                TextColumn::make('task.name')->label(__('timesheet::ui.task')),
                TextColumn::make('activity_note')->label(__('timesheet::ui.activity'))->wrap(),
                TextColumn::make('duration_seconds')->label(__('timesheet::ui.duration'))->formatStateUsing(fn ($state) => Duration::format((int) $state)),
                TextColumn::make('status')->label(__('timesheet::ui.status'))->badge()
                    ->formatStateUsing(fn (EntryStatus $state) => __('timesheet::ui.status_'.$state->value)),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('timesheet::ui.status'))->options([
                    EntryStatus::Submitted->value => __('timesheet::ui.status_submitted'),
                    EntryStatus::Approved->value => __('timesheet::ui.status_approved'),
                ]),
                Filter::make('work_dates')->label(__('timesheet::ui.work_date'))->schema([Grid::make(['sm' => 2])->schema([
                    DatePicker::make('from')->label(__('timesheet::ui.from')),
                    DatePicker::make('to')->label(__('timesheet::ui.to')),
                ])])->query(function (Builder $query, array $data): Builder {
                    $dates = Validator::make($data, ['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']])->validate();

                    return $query->when($dates['from'] ?? null, fn (Builder $query, string $date) => $query->where('work_date', '>=', $date))
                        ->when($dates['to'] ?? null, fn (Builder $query, string $date) => $query->where('work_date', '<=', $date));
                }),
            ])->selectCurrentPageOnly()
            ->toolbarActions([
                $this->reviewAction(ApprovalTransition::Approve, 'approve'),
                $this->reviewAction(ApprovalTransition::Return, 'return'),
                $this->reviewAction(ApprovalTransition::Reopen, 'reopen'),
            ])->defaultSort('work_date', 'desc');
    }

    private function reviewAction(ApprovalTransition $transition, string $name): BulkAction
    {
        $action = BulkAction::make($name)->label(__('timesheet::ui.'.$name))->requiresConfirmation()
            ->modalSubmitActionLabel((string) __('timesheet::ui.'.$name))
            ->modalDescription(__('timesheet::ui.review_help_'.$name))
            ->fetchSelectedRecords(false)
            ->visible(fn (): bool => app(TimesheetAccess::class)->allows($this->actor(), $transition->capability()))
            ->deselectRecordsAfterCompletion()
            ->action(function (array $data, BulkAction $action) use ($transition): void {
                $validated = Validator::make(['ids' => $this->selectedTableRecords], [
                    'ids' => ['required', 'array', 'max:500'], 'ids.*' => ['required', 'integer', 'min:1'],
                ])->validate();
                $ids = array_map(intval(...), array_values($validated['ids']));
                $actor = $this->actor();
                $service = app(ApprovalService::class);

                try {
                    match ($transition) {
                        ApprovalTransition::Approve => $service->approve($actor, $ids),
                        ApprovalTransition::Return => $service->return($actor, $ids, (string) ($data['reason'] ?? '')),
                        ApprovalTransition::Reopen => $service->reopen($actor, $ids, (string) ($data['reason'] ?? '')),
                        ApprovalTransition::Submit => abort(403),
                    };
                } catch (ValidationException $exception) {
                    if (isset($exception->errors()['reason'])) {
                        $this->validateAction(fn () => throw $exception);
                    }
                    Notification::make()->danger()->title($exception->getMessage())->send();
                    $action->halt();
                } catch (AuthorizationException) {
                    Notification::make()->danger()->title(__('timesheet::approval.not_allowed'))->send();
                    $action->halt();
                }
            });

        return $transition === ApprovalTransition::Approve ? $action : $action->schema([
            Textarea::make('reason')->label(__('timesheet::ui.reason'))->rows(3)
                ->placeholder(__('timesheet::ui.review_reason_prompt'))->required()->maxLength(1000),
        ]);
    }
}
