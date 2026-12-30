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
use Filament\Schemas\Components\Grid;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Enums\ClientType;
use Mebron\Timesheet\Filament\TimesheetPlugin;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Models\Task;
use Mebron\Timesheet\Services\MasterDataService;
use Mebron\Timesheet\Services\RoleSettingsService;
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
            ->modalHeading(__('timesheet::ui.create_record', ['record' => static::getModelLabel()]))
            ->modalWidth('2xl')
            ->modalSubmitActionLabel((string) __('timesheet::ui.create'))
            ->successNotificationTitle(__('timesheet::ui.record_saved'))
            ->action(fn (array $data, Action $action) => self::saveRecord(null, $data, $action));
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label(__('timesheet::ui.name'))->searchable()->sortable(),
            TextColumn::make('code')->label(__('timesheet::ui.code'))->searchable(),
            TextColumn::make('archived_at')->label(__('timesheet::ui.archived'))->dateTime()->placeholder('—')->sortable(),
        ])->recordActions([
            Action::make('edit')->label(__('timesheet::ui.edit'))->schema(static::fields())
                ->modalHeading(__('timesheet::ui.edit_record', ['record' => static::getModelLabel()]))
                ->modalWidth('2xl')
                ->modalSubmitActionLabel((string) __('timesheet::ui.save_changes'))
                ->successNotificationTitle(__('timesheet::ui.record_saved'))
                ->fillForm(fn (Model $record): array => $record->only(['name', 'code', 'client_id', 'project_id']))
                ->action(fn (Model $record, array $data, Action $action) => self::saveRecord($record, $data, $action)),
            Action::make('archive')->label(__('timesheet::ui.archive'))->color('warning')->requiresConfirmation()
                ->modalDescription(__('timesheet::ui.archive_help'))
                ->modalSubmitActionLabel((string) __('timesheet::ui.archive'))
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
            Action::make('unarchive')->label(__('timesheet::ui.unarchive'))->color('gray')->requiresConfirmation()
                ->modalDescription(__('timesheet::ui.unarchive_help'))
                ->modalSubmitActionLabel((string) __('timesheet::ui.unarchive'))
                ->successNotificationTitle(__('timesheet::ui.record_unarchived'))
                ->visible(fn (Model $record): bool => $record->getAttribute('archived_at') !== null)
                ->action(function (Model $record, Action $action): void {
                    $actor = static::actor();
                    if (! $record instanceof Client && ! $record instanceof Project && ! $record instanceof Task) {
                        abort(404);
                    }

                    try {
                        app(MasterDataService::class)->unarchive($actor, $record);
                    } catch (DomainException) {
                        Notification::make()->danger()->title(__('timesheet::ui.cannot_unarchive'))->send();
                        $action->halt();
                    }
                }),
            ...static::membershipActions(),
        ])->defaultSort('name');
    }

    /** @return array<int, Component> */
    protected static function fields(): array
    {
        return [
            Grid::make(['sm' => 3])->schema([
                TextInput::make('name')->label(__('timesheet::ui.name'))->required()->maxLength(255)
                    ->columnSpan(['sm' => 2]),
                TextInput::make('code')->label(__('timesheet::ui.code'))->trim()->required()->maxLength(64)
                    ->helperText(__('timesheet::ui.code_help'))
                    ->regex('/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/')
                    ->validationMessages(['regex' => __('timesheet::ui.code_help')]),
            ]),
        ];
    }

    /** @return list<Action> */
    protected static function membershipActions(): array
    {
        if (static::getModel() === Client::class) {
            return [self::contactAction()];
        }

        return [
            Action::make('members')->label(__('timesheet::ui.members'))
                ->modalWidth('lg')
                ->modalSubmitActionLabel((string) __('timesheet::ui.save_assignments'))
                ->successNotificationTitle(__('timesheet::ui.assignments_saved'))
                ->modalDescription(fn (Project|Task $record) => __('timesheet::ui.'.($record instanceof Task ? 'task_members_help' : 'project_members_help')))
                ->schema(fn (Project|Task $record): array => [
                    Select::make('ids')->label(__('timesheet::ui.staff'))->multiple()->searchable()->preload()
                        ->placeholder(__('timesheet::ui.choose_staff'))
                        ->searchPrompt(__('timesheet::ui.staff_search'))
                        ->noSearchResultsMessage(__('timesheet::ui.no_staff_match'))
                        ->options(fn (): array => self::staffOptions($record))
                        ->getSearchResultsUsing(fn (string $search): array => self::staffOptions($record, $search))
                        ->getOptionLabelsUsing(fn (array $values): array => self::staffOptions($record, selected: $values)),
                ])
                ->fillForm(function (Project|Task $record): array {
                    static::actor();

                    $members = $record->users();

                    return ['ids' => array_map(strval(...), $members->pluck($members->getRelated()->getQualifiedKeyName())->all())];
                })
                ->action(function (Project|Task $record, array $data, Action $action): void {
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
                        throw self::formError($action, 'ids', 'invalid_members');
                    }
                }),
        ];
    }

    private static function contactAction(): Action
    {
        return Action::make('contact')->label(__('timesheet::ui.client_contact'))
            ->visible(fn (Client $record): bool => $record->getAttribute('type') === ClientType::External)
            ->modalWidth('lg')
            ->modalSubmitActionLabel((string) __('timesheet::ui.save_changes'))
            ->successNotificationTitle(__('timesheet::ui.record_saved'))
            ->schema(fn (Client $record): array => [
                Select::make('user_id')->label(__('timesheet::ui.client_contact'))->searchable()->preload()
                    ->placeholder(__('timesheet::ui.no_contact'))
                    ->noSearchResultsMessage(__('timesheet::ui.no_contact_matches'))
                    ->options(fn (): array => self::staffOptions($record))
                    ->getSearchResultsUsing(fn (string $search): array => self::staffOptions($record, $search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => self::staffOptions($record, selected: [$value])[(int) $value] ?? null),
            ])
            ->fillForm(function (Client $record): array {
                static::actor();
                $userId = DB::table('timesheet_client_contacts')->where('client_id', $record->getKey())->value('user_id');

                return ['user_id' => $userId === null ? null : (string) $userId];
            })
            ->action(function (Client $record, array $data, Action $action): void {
                $actor = static::actor();
                $data = Validator::make($data, ['user_id' => ['nullable', 'integer']])->validate();

                try {
                    app(MasterDataService::class)->setClientContact(
                        $actor, (int) $record->getKey(), isset($data['user_id']) ? (int) $data['user_id'] : null,
                    );
                } catch (DomainException) {
                    throw self::formError($action, 'user_id', 'invalid_contact');
                }
            });
    }

    /**
     * @param  array<array-key, mixed>|null  $selected
     * @return array<int, string>
     */
    private static function staffOptions(Client|Project|Task $record, string $search = '', ?array $selected = null): array
    {
        static::actor();
        $user = app(HostUser::class)->model();
        $key = $user->getQualifiedKeyName();
        $query = $selected === null
            ? app(RoleSettingsService::class)->users(contact: $record instanceof Client)
            : $user->newQuery();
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
            $id = (int) $member->getKey();
            $label = HostUser::label($member);
            $options[$id] = $label === "#{$id}" ? $label : "{$label} (#{$id})";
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
    private static function saveRecord(?Model $record, array $data, Action $action): void
    {
        try {
            static::persist(static::actor(), $record, $data);
        } catch (UniqueConstraintViolationException) {
            throw self::formError($action, 'code', 'duplicate_code');
        } catch (DomainException) {
            throw self::formError($action, 'name', 'cannot_save_master');
        }
    }

    private static function formError(Action $action, string $field, string $message): ValidationException
    {
        $index = $action->getNestingIndex();
        $key = $index === null ? $field : "mountedActions.{$index}.data.{$field}";

        return ValidationException::withMessages([$key => (string) __('timesheet::ui.'.$message)]);
    }
}
