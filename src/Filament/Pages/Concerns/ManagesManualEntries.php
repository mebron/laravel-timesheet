<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Pages\Concerns;

use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Illuminate\Contracts\Auth\Authenticatable;
use Mebron\Timesheet\Enums\EntryType;
use Mebron\Timesheet\Filament\Support\TaskPicker;
use Mebron\Timesheet\Models\TimeEntry;
use Mebron\Timesheet\Policies\TimeEntryPolicy;
use Mebron\Timesheet\Services\TimeEntryService;
use Mebron\Timesheet\Support\RecordingScope;
use Mebron\Timesheet\Support\WorkCalendar;

trait ManagesManualEntries
{
    abstract protected function actor(): Authenticatable;

    public function createManualAction(): Action
    {
        return Action::make('createManual')->label(__('timesheet::ui.add_time'))->schema($this->manualFields())
            ->modalSubmitActionLabel((string) __('timesheet::ui.save_entry'))
            ->successNotificationTitle(__('timesheet::ui.entry_saved'))
            ->visible(fn (): bool => config('timesheet.features.manual') === true)
            ->action(function (array $data): void {
                $actor = $this->actor();
                app(RecordingScope::class)->authorize($actor, 'manual');
                $this->validateAction(function () use ($actor, $data): void {
                    $data['task_id'] = TaskPicker::resolve($actor, $data);
                    app(TimeEntryService::class)->createManual($actor, $data);
                });
            });
    }

    public function editManualAction(): Action
    {
        return Action::make('editManual')->label(__('timesheet::ui.edit_time'))->schema($this->manualFields())
            ->modalSubmitActionLabel((string) __('timesheet::ui.save_changes'))
            ->successNotificationTitle(__('timesheet::ui.entry_saved'))
            ->fillForm(function (array $arguments): array {
                $entry = $this->manualEntry($arguments);
                abort_unless(app(TimeEntryPolicy::class)->update($this->actor(), $entry), 403);
                $project = $entry->task()->firstOrFail()->project()->firstOrFail();
                $seconds = (int) $entry->getAttribute('duration_seconds');

                return [
                    'client_id' => $project->getAttribute('client_id'),
                    'project_id' => $project->getKey(),
                    'task_id' => $entry->getAttribute('task_id'),
                    'work_date' => $entry->getAttribute('work_date'),
                    'duration' => sprintf('%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60)),
                    'activity_note' => $entry->getAttribute('activity_note'),
                ];
            })
            ->action(function (array $arguments, array $data): void {
                $entry = $this->manualEntry($arguments);
                $actor = $this->actor();
                $this->validateAction(function () use ($actor, $entry, $data): void {
                    $data['task_id'] = TaskPicker::resolve($actor, $data);
                    app(TimeEntryService::class)->update($actor, $entry, $data);
                });
            });
    }

    public function deleteManualAction(): Action
    {
        return Action::make('deleteManual')->label(__('timesheet::ui.delete_time'))->color('danger')->requiresConfirmation()
            ->modalDescription(__('timesheet::ui.delete_entry_help'))
            ->modalSubmitActionLabel((string) __('timesheet::ui.delete_time'))
            ->successNotificationTitle(__('timesheet::ui.entry_deleted'))
            ->action(function (array $arguments): void {
                app(TimeEntryService::class)->delete($this->actor(), $this->manualEntry($arguments));
            });
    }

    /** @return list<Component> */
    private function manualFields(): array
    {
        return [
            Grid::make(['md' => 3])->schema(TaskPicker::fields($this->actor(...))),
            Grid::make(['sm' => 2])->schema([
                DatePicker::make('work_date')->label(__('timesheet::ui.work_date'))->required()
                    ->default(fn () => app(WorkCalendar::class)->today()->toDateString())
                    ->maxDate(fn () => app(WorkCalendar::class)->today()->toDateString()),
                TextInput::make('duration')->label(__('timesheet::ui.duration_hm'))->required()->placeholder('01:30')
                    ->helperText(__('timesheet::ui.duration_help'))
                    ->validationMessages(['regex' => __('timesheet::ui.duration_help')])
                    ->regex('/\\A[0-9]{2}:[0-5][0-9]\\z/'),
            ]),
            Textarea::make('activity_note')->label(__('timesheet::ui.activity'))->rows(4)
                ->placeholder(__('timesheet::ui.activity_prompt'))->required()->maxLength(4000),
        ];
    }

    /** @param array<string, mixed> $arguments */
    private function manualEntry(array $arguments): TimeEntry
    {
        $actor = $this->actor();
        $entry = TimeEntry::query()->where('user_id', $actor->getAuthIdentifier())
            ->findOrFail((int) ($arguments['entry'] ?? 0));
        $type = $entry->getAttribute('entry_type');
        app(RecordingScope::class)->authorize($actor, $type instanceof EntryType ? $type->value : EntryType::Manual->value);

        return $entry;
    }
}
