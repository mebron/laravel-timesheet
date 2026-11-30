<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources;

use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Filament\TimesheetPlugin;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Services\MasterDataService;
use Mebron\Timesheet\Services\TimesheetAccess;
use Mebron\Timesheet\Support\HostUser;

/**
 * @template TModel of Client|Project|Task
 *
 * @extends resource<TModel>
 */
abstract class MasterResource extends Resource
{
    protected static bool $isScopedToTenant = false;

    abstract protected static function nameKey(): string;

    /** @param array<string, mixed> $data */
    abstract protected static function persist(Authenticatable $actor, ?Model $record, array $data): void;

    public static function canViewAny(): bool
    {
        if (! TimesheetPlugin::isPanelActive(Filament::getCurrentPanel())) {
            return false;
        }

        $actor = Filament::auth()->user();

        return $actor instanceof Authenticatable && app(TimesheetAccess::class)->allows($actor, Capability::Manage);
    }

    /** @return Builder<TModel> */
    public static function getEloquentQuery(): Builder
    {
        static::actor();

        return parent::getEloquentQuery();
    }

    public static function getNavigationGroup(): string
    {
        return (string) __('timesheet::ui.group');
    }

    public static function getModelLabel(): string
    {
        return (string) __('timesheet::ui.'.static::nameKey());
    }

    public static function getPluralModelLabel(): string
    {
        return (string) __('timesheet::ui.'.static::nameKey().'_plural');
    }

    public static function createAction(): Action
    {
        return Action::make('create')->label(__('timesheet::ui.create'))->schema(static::fields())
            ->action(fn (array $data) => self::saveRecord(null, $data));
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label(__('timesheet::ui.name'))->searchable()->sortable(),
            TextColumn::make('code')->label(__('timesheet::ui.code'))->searchable(),
            TextColumn::make('archived_at')->label(__('timesheet::ui.archived'))->dateTime()->placeholder('—')->sortable(),
        ])->recordActions([
            Action::make('edit')->label(__('timesheet::ui.edit'))->schema(static::fields())
                ->fillForm(fn (Model $record): array => $record->only(['name', 'code', 'client_id', 'project_id']))
                ->action(fn (Model $record, array $data) => self::saveRecord($record, $data)),
            Action::make('archive')->label(__('timesheet::ui.archive'))->color('warning')->requiresConfirmation()
                ->visible(fn (Model $record): bool => $record->getAttribute('archived_at') === null)
                ->action(function (Model $record): void {
                    $actor = static::actor();
                    if (! $record instanceof Client && ! $record instanceof Project && ! $record instanceof Task) {
                        abort(404);
                    }

                    try {
                        app(MasterDataService::class)->archive($actor, $record);
                    } catch (DomainException) {
                        Notification::make()->danger()->title(__('timesheet::ui.cannot_archive'))->send();
                    }
                }),
            ...static::membershipActions(),
        ])->defaultSort('name');
    }

    /** @return array<int, Component> */
    protected static function fields(): array
    {
        return [
            TextInput::make('name')->label(__('timesheet::ui.name'))->required()->maxLength(255),
            TextInput::make('code')->label(__('timesheet::ui.code'))->required()->maxLength(64),
        ];
    }

    /** @return list<Action> */
    protected static function membershipActions(): array
    {
        if (static::getModel() === Client::class) {
            return [];
        }

        return [
            Action::make('members')->label(__('timesheet::ui.members'))
                ->schema(fn (Project|Task $record): array => [
                    Select::make('ids')->label(__('timesheet::ui.staff'))->multiple()->searchable()->preload()
                        ->options(fn (): array => self::staffOptions($record))
                        ->getSearchResultsUsing(fn (string $search): array => self::staffOptions($record, $search))
                        ->getOptionLabelsUsing(fn (array $values): array => self::staffOptions($record, selected: $values)),
                ])
                ->fillForm(function (Project|Task $record): array {
                    static::actor();

                    $members = $record->users();

                    return ['ids' => array_map(strval(...), $members->pluck($members->getRelated()->getQualifiedKeyName())->all())];
                })
                ->action(function (Project|Task $record, array $data): void {
                    $actor = static::actor();
                    $data = Validator::make($data, ['ids' => ['array', 'max:500'], 'ids.*' => ['integer']])->validate();
                    $ids = array_map(intval(...), array_values($data['ids'] ?? []));

                    try {
                        $service = app(MasterDataService::class);
                        if ($record instanceof Project) {
                            $service->setProjectMembers($actor, (int) $record->getKey(), $ids);
                        } else {
                            $service->setTaskMembers($actor, (int) $record->getAttribute('project_id'), (int) $record->getKey(), $ids);
                        }
                    } catch (DomainException) {
                        throw ValidationException::withMessages(['ids' => (string) __('timesheet::ui.invalid_members')]);
                    }
                }),
        ];
    }

    /**
     * @param  array<array-key, mixed>|null  $selected
     * @return array<int, string>
     */
    private static function staffOptions(Project|Task $record, string $search = '', ?array $selected = null): array
    {
        static::actor();
        $user = app(HostUser::class)->model();
        $key = $user->getQualifiedKeyName();
        $query = $user->newQuery();
        $columns = $user->getConnection()->getSchemaBuilder()->getColumnListing($user->getTable());
        $searchable = array_intersect(['name', 'email'], $columns);

        if ($record instanceof Task) {
            $query->whereIn($key, $user->getConnection()->table('timesheet_project_user')
                ->select('user_id')->where('project_id', $record->getAttribute('project_id')));
        }

        if ($selected !== null) {
            $ids = Validator::make(['ids' => $selected], ['ids' => ['array', 'max:500'], 'ids.*' => ['integer']])->validate();
            $query->whereKey($ids['ids']);
        } else {
            $search = mb_substr(trim($search), 0, 128);
            if ($search !== '') {
                $query->where(function (Builder $matches) use ($key, $search, $searchable, $user): void {
                    $matches->whereRaw('1 = 0');
                    if (preg_match('/\A-?[0-9]+\z/', $search) === 1) {
                        $matches->orWhere($key, (int) $search);
                    }
                    foreach ($searchable as $column) {
                        $matches->orWhereLike($user->qualifyColumn($column), '%'.$search.'%');
                    }
                });
            }

            if (in_array('name', $searchable, true)) {
                $query->orderBy($user->qualifyColumn('name'));
            }
            $query->limit(50);
        }

        $options = [];
        $fields = [$key, ...array_map($user->qualifyColumn(...), array_values($searchable))];
        foreach ($query->orderBy($key)->get($fields) as $member) {
            $attributes = $member->getAttributes();
            $label = $attributes['name'] ?? null;
            if (! is_string($label) || trim($label) === '') {
                $label = $attributes['email'] ?? null;
            }
            $id = (int) $member->getKey();
            $options[$id] = is_string($label) && trim($label) !== '' ? "{$label} (#{$id})" : "#{$id}";
        }

        return $options;
    }

    protected static function actor(): Authenticatable
    {
        abort_unless(static::canViewAny(), 403);
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof Authenticatable, 403);

        return $actor;
    }

    /** @param array<string, mixed> $data */
    private static function saveRecord(?Model $record, array $data): void
    {
        try {
            static::persist(static::actor(), $record, $data);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => (string) __('timesheet::ui.duplicate_code')]);
        } catch (DomainException) {
            throw ValidationException::withMessages(['name' => (string) __('timesheet::ui.cannot_save_master')]);
        }
    }
}
