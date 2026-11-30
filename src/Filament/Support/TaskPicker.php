<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Support;

use Closure;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Validator;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Services\TimesheetAccess;

final class TaskPicker
{
    /** @param Closure(): Authenticatable $actor
     * @return list<Select>
     */
    public static function fields(Closure $actor): array
    {
        return [
            self::select('client', $actor)->live()->afterStateUpdated(function (Set $set): void {
                $set('project_id', null);
                $set('task_id', null);
            }),
            self::select('project', $actor)->live()->disabled(fn (Get $get): bool => ! $get('client_id'))
                ->placeholder(fn (Get $get) => __('timesheet::ui.'.($get('client_id') ? 'choose_project' : 'choose_client_first')))
                ->afterStateUpdated(fn (Set $set) => $set('task_id', null)),
            self::select('task', $actor)->disabled(fn (Get $get): bool => ! $get('project_id'))
                ->placeholder(fn (Get $get) => __('timesheet::ui.'.($get('project_id') ? 'choose_task' : 'choose_project_first'))),
        ];
    }

    /** @param array<string, mixed> $data */
    public static function resolve(Authenticatable $actor, array $data): int
    {
        $data = Validator::make($data, [
            'client_id' => ['required', 'integer', 'min:1'],
            'project_id' => ['required', 'integer', 'min:1'],
            'task_id' => ['required', 'integer', 'min:1'],
        ])->validate();

        $task = Task::query()->where('project_id', $data['project_id'])
            ->whereHas('project', fn ($project) => $project->where('client_id', $data['client_id']))
            ->find((int) $data['task_id']);

        if ($task === null || ! app(TimesheetAccess::class)->mayRecord($actor, $task)) {
            throw new AuthorizationException;
        }

        return (int) $task->getKey();
    }

    /** @param Closure(): Authenticatable $actor */
    private static function select(string $name, Closure $actor): Select
    {
        return Select::make($name.'_id')->label(__('timesheet::ui.'.$name))->required()->searchable()->preload()
            ->placeholder(__('timesheet::ui.choose_'.$name))
            ->noSearchResultsMessage(__('timesheet::ui.no_assigned_work'))
            ->options(fn (Get $get): array => self::options($actor(), $name, $get))
            ->getSearchResultsUsing(fn (string $search, Get $get): array => self::options($actor(), $name, $get, $search))
            ->getOptionLabelUsing(function (mixed $value, Get $get) use ($actor, $name): ?string {
                return self::options($actor(), $name, $get, selected: (int) $value)[(int) $value] ?? null;
            });
    }

    /** @return array<int, string> */
    private static function options(Authenticatable $actor, string $name, Get $get, string $search = '', ?int $selected = null): array
    {
        $id = $actor->getAuthIdentifier();

        if (($name !== 'client' && ! $get('client_id')) || ($name === 'task' && ! $get('project_id'))) {
            return [];
        }

        $query = Task::query()->join('timesheet_projects as p', 'p.id', '=', 'timesheet_tasks.project_id')
            ->join('timesheet_clients as c', 'c.id', '=', 'p.client_id')
            ->join('timesheet_project_user as pu', 'pu.project_id', '=', 'p.id')
            ->join('timesheet_task_user as tu', 'tu.task_id', '=', 'timesheet_tasks.id')
            ->where('pu.user_id', $id)->where('tu.user_id', $id)
            ->whereNull('c.archived_at')->whereNull('p.archived_at')->whereNull('timesheet_tasks.archived_at');

        if ($name !== 'client') {
            $query->where('c.id', (int) $get('client_id'));
        }
        if ($name === 'task') {
            $query->where('p.id', (int) $get('project_id'));
        }

        $table = match ($name) {
            'client' => 'c',
            'project' => 'p',
            default => 'timesheet_tasks',
        };

        if ($selected !== null) {
            $query->where($table.'.id', $selected);
        } else {
            $query->whereLike($table.'.name', '%'.$search.'%');
        }

        $values = [];
        foreach ($query->toBase()->distinct()->orderBy($table.'.name')->orderBy($table.'.id')->limit(40)
            ->pluck($table.'.name', $table.'.id') as $key => $value) {
            $values[(int) $key] = (string) $value;
        }

        return $values;
    }
}
