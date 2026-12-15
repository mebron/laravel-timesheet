<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Services;

use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Mebron\Timesheet\Enums\Services\ServiceStatus;
use Mebron\Timesheet\Filament\Resources\Services\Pages\CreateClientService;
use Mebron\Timesheet\Filament\Resources\Services\Pages\ListClientServices;
use Mebron\Timesheet\Filament\Resources\Services\Pages\ViewClientService;
use Mebron\Timesheet\Filament\Resources\Services\Schemas\CycleInfolist;
use Mebron\Timesheet\Filament\TimesheetPlugin;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Services\ClientService;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Services\ClientServices\ServiceAccess;
use Mebron\Timesheet\Services\ClientServices\ServiceQueries;
use Mebron\Timesheet\Services\RoleSettingsService;
use Mebron\Timesheet\Support\HostUser;

/** @extends resource<ClientService> */
final class ClientServiceResource extends Resource
{
    private const int OPTION_LIMIT = 500;

    protected static ?string $model = ClientService::class;

    protected static ?string $slug = 'timesheet/client-services';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isScopedToTenant = false;

    /** Managers see every service; staff who work on services reach the ones they are assigned to. */
    public static function canViewAny(): bool
    {
        $actor = self::currentActor();

        if ($actor === null) {
            return false;
        }

        $access = app(ServiceAccess::class);

        return $access->canManage($actor) || $access->canWork($actor);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return self::canManage();
    }

    public static function canCreate(): bool
    {
        return self::canManage();
    }

    public static function canView(Model $record): bool
    {
        $actor = self::currentActor();

        return $actor !== null && $record instanceof ClientService && app(ServiceAccess::class)->worksOn($actor, $record);
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canManage(): bool
    {
        $actor = self::currentActor();

        return $actor !== null && app(ServiceAccess::class)->canManage($actor);
    }

    /** @return Builder<ClientService> */
    public static function getEloquentQuery(): Builder
    {
        $actor = self::actor();

        if (app(ServiceAccess::class)->canManage($actor)) {
            return app(ServiceQueries::class)->forManager($actor, [])->reorder();
        }

        $key = $actor->getAuthIdentifier();

        return parent::getEloquentQuery()->with(['client', 'assignee', 'reviewer'])
            ->where(fn (Builder $query) => $query->where('assigned_user_id', $key)->orWhere('reviewer_user_id', $key));
    }

    public static function getNavigationGroup(): string
    {
        return (string) __('timesheet::services.nav_group');
    }

    public static function getModelLabel(): string
    {
        return self::t('model');
    }

    public static function getPluralModelLabel(): string
    {
        return self::t('plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    public static function infolist(Schema $schema): Schema
    {
        return CycleInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label(self::t('name'))->searchable()->sortable(),
            TextColumn::make('client.name')->label(self::t('client'))->searchable(),
            TextColumn::make('template.name')->label(self::t('template'))->placeholder(self::t('custom')),
            TextColumn::make('frequency')->label(self::t('frequency'))
                ->formatStateUsing(fn (mixed $state): string => self::enumLabel($state)),
            TextColumn::make('assignee')->label(self::t('assignee'))
                ->state(fn (ClientService $record): ?string => self::userLabel($record->assignee)),
            TextColumn::make('status')->label(self::t('status'))->badge()
                ->formatStateUsing(fn (mixed $state): string => self::enumLabel($state)),
            TextColumn::make('start_date')->label(self::t('start_date'))->date()->sortable(),
        ])->filters([
            SelectFilter::make('client_id')->label(self::t('client'))->searchable()
                ->options(fn (): array => self::clientFilterOptions()),
            SelectFilter::make('template_id')->label(self::t('template'))
                ->options(fn (): array => self::templateOptions(includeArchived: true)),
            SelectFilter::make('assigned_user_id')->label(self::t('staff'))->searchable()
                ->visible(fn (): bool => self::canManage())
                ->options(fn (): array => self::staffOptions()),
            SelectFilter::make('status')->label(self::t('status'))
                ->options(ServiceTemplateResource::enumOptions(ServiceStatus::class)),
        ])->recordActions([
            Action::make('view')->label(self::t('open'))
                ->url(fn (ClientService $record): string => self::getUrl('view', ['record' => $record])),
        ])->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClientServices::route('/'),
            'create' => CreateClientService::route('/create'),
            'view' => ViewClientService::route('/{record}'),
        ];
    }

    public static function actor(): Authenticatable
    {
        abort_unless(self::canViewAny(), 403);
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof Authenticatable, 403);

        return $actor;
    }

    /** @return array<string, string> */
    public static function clientOptions(): array
    {
        return Client::query()->whereNull('archived_at')->where('code', '!=', Client::INTERNAL_CODE)
            ->orderBy('name')->limit(self::OPTION_LIMIT)->pluck('name', 'id')
            ->mapWithKeys(fn (mixed $name, int|string $id): array => [(string) $id => (string) $name])->all();
    }

    /**
     * Managers filter by any client; other staff only by clients of services they work on.
     *
     * @return array<string, string>
     */
    public static function clientFilterOptions(): array
    {
        if (self::canManage()) {
            return self::clientOptions();
        }

        return Client::query()->whereIn('id', self::getEloquentQuery()->reorder()->select('client_id'))
            ->orderBy('name')->limit(self::OPTION_LIMIT)->pluck('name', 'id')
            ->mapWithKeys(fn (mixed $name, int|string $id): array => [(string) $id => (string) $name])->all();
    }

    /** @return array<string, string> */
    public static function templateOptions(bool $includeArchived = false): array
    {
        return ServiceTemplate::query()->where('is_custom', false)
            ->when(! $includeArchived, fn (Builder $query) => $query->whereNull('archived_at'))
            ->orderBy('name')->pluck('name', 'id')
            ->mapWithKeys(fn (mixed $name, int|string $id): array => [(string) $id => (string) $name])->all();
    }

    /** @return array<string, string> */
    public static function staffOptions(): array
    {
        $options = [];
        foreach (app(RoleSettingsService::class)->users()->limit(self::OPTION_LIMIT)->get() as $user) {
            $options[(string) $user->getKey()] = HostUser::label($user);
        }

        asort($options);

        return $options;
    }

    public static function userLabel(mixed $user): ?string
    {
        return $user instanceof Model ? HostUser::label($user) : null;
    }

    public static function enumLabel(mixed $state): string
    {
        $value = $state instanceof \BackedEnum ? (string) $state->value : (string) $state;

        return ucfirst(str_replace('_', ' ', $value));
    }

    /** Shows a domain error code from the services as a translated danger notification. */
    public static function notifyDomainError(DomainException $exception): void
    {
        $key = 'timesheet::services.errors.'.$exception->getMessage();
        $message = __($key);

        Notification::make()->danger()
            ->title(is_string($message) && $message !== $key ? $message : self::t('generic', 'errors'))
            ->send();
    }

    public static function t(string $key, string $group = 'client_services'): string
    {
        return (string) __('timesheet::services.'.$group.'.'.$key);
    }

    private static function currentActor(): ?Authenticatable
    {
        if (! TimesheetPlugin::isPanelActive(Filament::getCurrentPanel())) {
            return null;
        }

        $actor = Filament::auth()->user();

        return $actor instanceof Authenticatable ? $actor : null;
    }
}
