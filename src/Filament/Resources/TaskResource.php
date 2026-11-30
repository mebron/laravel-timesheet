<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources;

use Filament\Forms\Components\Select;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Mebron\Timesheet\Filament\Resources\Pages\ListTasks;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Services\MasterDataService;

/** @extends MasterResource<Task> */
final class TaskResource extends MasterResource
{
    protected static ?string $model = Task::class;

    protected static ?string $slug = 'timesheet/tasks';

    protected static function nameKey(): string
    {
        return 'task';
    }

    public static function getPages(): array
    {
        return ['index' => ListTasks::route('/')];
    }

    protected static function fields(): array
    {
        $projects = function (string $search = ''): array {
            self::actor();

            return Project::query()->whereNull('archived_at')
                ->whereHas('client', fn ($client) => $client->whereNull('archived_at'))
                ->whereLike('name', '%'.mb_substr(trim($search), 0, 128).'%')
                ->orderBy('name')->orderBy('id')->limit(30)->pluck('name', 'id')->all();
        };

        return [
            Select::make('project_id')->label(__('timesheet::ui.project'))->required()->searchable()->preload()
                ->placeholder(__('timesheet::ui.choose_project'))
                ->noSearchResultsMessage(__('timesheet::ui.no_active_projects'))
                ->options($projects)
                ->getSearchResultsUsing($projects)
                ->getOptionLabelUsing(function (mixed $value): ?string {
                    self::actor();
                    $name = Project::query()->whereKey($value)->value('name');

                    return is_string($name) ? $name : null;
                }),
            ...parent::fields(),
        ];
    }

    protected static function persist(Authenticatable $actor, ?Model $record, array $data): void
    {
        app(MasterDataService::class)->saveTask(
            $actor,
            $record === null ? null : (int) $record->getKey(),
            (int) $data['project_id'],
            (string) $data['name'],
            (string) $data['code'],
        );
    }
}
