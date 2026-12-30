<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Services;

use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Mebron\Timesheet\Contracts\Services\DocumentStore;
use Mebron\Timesheet\Enums\Services\AwaitsClient;
use Mebron\Timesheet\Enums\Services\DueAnchor;
use Mebron\Timesheet\Enums\Services\DueUnit;
use Mebron\Timesheet\Enums\Services\FieldType;
use Mebron\Timesheet\Enums\Services\Frequency;
use Mebron\Timesheet\Filament\Resources\Services\Pages\CreateServiceTemplate;
use Mebron\Timesheet\Filament\Resources\Services\Pages\EditServiceTemplate;
use Mebron\Timesheet\Filament\Resources\Services\Pages\ListServiceTemplates;
use Mebron\Timesheet\Filament\TimesheetPlugin;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Services\ClientServices\ServiceAccess;
use Mebron\Timesheet\Services\ClientServices\TemplateService;

/** @extends resource<ServiceTemplate> */
final class ServiceTemplateResource extends Resource
{
    protected static ?string $model = ServiceTemplate::class;

    protected static ?string $slug = 'timesheet/service-templates';

    protected static bool $isScopedToTenant = false;

    public static function canViewAny(): bool
    {
        if (! TimesheetPlugin::isPanelActive(Filament::getCurrentPanel())) {
            return false;
        }

        $actor = Filament::auth()->user();

        return $actor instanceof Authenticatable && app(ServiceAccess::class)->canManage($actor);
    }

    public static function canCreate(): bool
    {
        return self::canViewAny();
    }

    public static function canEdit(Model $record): bool
    {
        return self::canViewAny();
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /** @return Builder<ServiceTemplate> */
    public static function getEloquentQuery(): Builder
    {
        self::actor();

        return parent::getEloquentQuery()->where('is_custom', false);
    }

    public static function getNavigationGroup(): string
    {
        return (string) __('timesheet::services.nav_group');
    }

    public static function getModelLabel(): string
    {
        return (string) __('timesheet::services.templates.model');
    }

    public static function getPluralModelLabel(): string
    {
        return (string) __('timesheet::services.templates.plural');
    }

    public static function form(Schema $schema): Schema
    {
        $t = fn (string $key): string => (string) __('timesheet::services.templates.'.$key);
        $reminderKeys = array_keys((array) config('timesheet.services.reminders', []));

        return $schema->components([
            Grid::make(['sm' => 3])->schema([
                TextInput::make('name')->label($t('name'))->required()->maxLength(255),
                TextInput::make('code')->label($t('code'))->trim()->required()->maxLength(64),
                Select::make('frequency')->label($t('frequency'))->required()->native(false)
                    ->options(self::enumOptions(Frequency::class)),
            ]),
            TextInput::make('description')->label($t('description'))->maxLength(65535)->columnSpanFull(),
            Section::make($t('due_rule'))->description($t('due_rule_help'))->statePath('due_rule')->schema([
                Grid::make(['sm' => 3])->schema([
                    Select::make('anchor')->label($t('anchor'))->native(false)->options(self::enumOptions(DueAnchor::class)),
                    TextInput::make('offset')->label($t('offset'))->numeric()->integer(),
                    Select::make('unit')->label($t('unit'))->native(false)->options(self::enumOptions(DueUnit::class)),
                ]),
            ]),
            Repeater::make('fields')->label($t('fields'))->addActionLabel($t('add'))->collapsible()->defaultItems(0)
                ->itemLabel(fn (array $state): ?string => $state['label'] ?? null)
                ->schema([
                    Grid::make(['sm' => 3])->schema([
                        TextInput::make('key')->label($t('field_key'))->required()->maxLength(64)
                            ->regex('/\A[a-z][a-z0-9]*(_[a-z0-9]+)*\z/'),
                        TextInput::make('label')->label($t('field_label'))->required()->maxLength(255),
                        Select::make('type')->label($t('field_type'))->required()->native(false)->live()
                            ->options(self::enumOptions(FieldType::class)),
                    ]),
                    TagsInput::make('options')->label($t('field_options'))
                        ->visible(fn ($get): bool => $get('type') === FieldType::Select->value),
                    Toggle::make('required')->label($t('required')),
                ]),
            Repeater::make('stages')->label($t('stages'))->helperText($t('stages_help'))->addActionLabel($t('add'))
                ->reorderable()->required()->minItems(1)->defaultItems(1)
                ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
                ->schema([
                    Grid::make(['sm' => 4])->schema([
                        TextInput::make('name')->label($t('stage_name'))->required()->maxLength(255),
                        TextInput::make('offset_days')->label($t('offset_days'))->numeric()->integer(),
                        Select::make('awaits_client')->label($t('awaits_client'))->native(false)
                            ->options(self::enumOptions(AwaitsClient::class)),
                        Toggle::make('is_filing')->label($t('is_filing'))->inline(false),
                    ]),
                ]),
            Repeater::make('documents')->label($t('documents'))->addActionLabel($t('add'))->defaultItems(0)
                ->schema([
                    Grid::make(['sm' => 3])->schema([
                        Select::make('document_type')->label($t('document_type'))->required()->native(false)
                            ->options(fn (): array => app(DocumentStore::class)->types())->distinct(),
                        TextInput::make('label')->label($t('document_label'))->required()->maxLength(255),
                        Toggle::make('required')->label($t('required'))->default(true)->inline(false),
                    ]),
                ]),
            Repeater::make('reminders')->label($t('reminders'))->helperText($t('reminders_help'))
                ->addActionLabel($t('add'))->defaultItems(0)->maxItems(count($reminderKeys))
                ->schema([
                    Grid::make(['sm' => 2])->schema([
                        Select::make('key')->label($t('reminder_key'))->required()->native(false)->distinct()
                            ->options(array_combine($reminderKeys, $reminderKeys)),
                        TextInput::make('value')->label($t('reminder_value'))->required()->maxLength(64),
                    ]),
                ]),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        $t = fn (string $key): string => (string) __('timesheet::services.templates.'.$key);

        return $table->columns([
            TextColumn::make('name')->label($t('name'))->searchable()->sortable(),
            TextColumn::make('code')->label($t('code'))->searchable(),
            TextColumn::make('frequency')->label($t('frequency'))->badge()
                ->formatStateUsing(fn (mixed $state): string => $state instanceof Frequency ? $state->value : (string) $state),
            TextColumn::make('stages_count')->label($t('stages_count'))->counts('stages'),
            IconColumn::make('archived')->label($t('archived'))->boolean()
                ->state(fn (ServiceTemplate $record): bool => $record->getAttribute('archived_at') !== null),
        ])->recordActions([
            Action::make('edit')->label((string) __('timesheet::ui.edit'))
                ->url(fn (ServiceTemplate $record): string => self::getUrl('edit', ['record' => $record])),
            Action::make('archive')->label($t('archive'))->color('warning')->requiresConfirmation()
                ->modalDescription($t('archive_help'))
                ->visible(fn (ServiceTemplate $record): bool => self::canViewAny() && $record->getAttribute('archived_at') === null)
                ->action(function (ServiceTemplate $record): void {
                    app(TemplateService::class)->archive(static::actor(), (int) $record->getKey());
                }),
            Action::make('unarchive')->label($t('unarchive'))->color('gray')->requiresConfirmation()
                ->modalDescription($t('unarchive_help'))
                ->visible(fn (ServiceTemplate $record): bool => self::canViewAny() && $record->getAttribute('archived_at') !== null)
                ->action(function (ServiceTemplate $record): void {
                    app(TemplateService::class)->unarchive(static::actor(), (int) $record->getKey());
                }),
        ])->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListServiceTemplates::route('/'),
            'create' => CreateServiceTemplate::route('/create'),
            'edit' => EditServiceTemplate::route('/{record}/edit'),
        ];
    }

    public static function actor(): Authenticatable
    {
        abort_unless(self::canViewAny(), 403);
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof Authenticatable, 403);

        return $actor;
    }

    /**
     * @param  class-string<\BackedEnum>  $enum
     * @return array<string, string>
     */
    public static function enumOptions(string $enum): array
    {
        $options = [];
        foreach ($enum::cases() as $case) {
            $options[(string) $case->value] = ucfirst(str_replace('_', ' ', (string) $case->value));
        }

        return $options;
    }

    /**
     * Flattens the form state into the array shape `TemplateData::fromArray` validates.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function toTemplateInput(array $data, bool $isCustom = false): array
    {
        $reminders = [];
        foreach ((array) ($data['reminders'] ?? []) as $row) {
            if (is_array($row) && ($row['key'] ?? null) !== null) {
                $reminders[(string) $row['key']] = $row['value'] ?? null;
            }
        }

        $stages = array_map(fn (array $stage): array => $stage + ['offset_days' => null], array_values((array) ($data['stages'] ?? [])));
        $fields = array_map(fn (array $field): array => [
            ...$field,
            'options' => ($field['type'] ?? null) === FieldType::Select->value ? array_values((array) ($field['options'] ?? [])) : null,
        ], array_values((array) ($data['fields'] ?? [])));

        return [
            'name' => $data['name'] ?? null,
            'code' => $data['code'] ?? null,
            'frequency' => $data['frequency'] ?? null,
            'description' => $data['description'] ?? null,
            'is_custom' => $isCustom,
            'due_rule' => $data['due_rule'] ?? null,
            'fields' => $fields,
            'stages' => $stages,
            'documents' => array_values((array) ($data['documents'] ?? [])),
            'reminder_settings' => $reminders === [] ? null : $reminders,
        ];
    }

    /**
     * Loads a template's children and reminder overrides into the shape the form edits.
     *
     * @return array<string, mixed>
     */
    public static function toFormState(ServiceTemplate $template): array
    {
        $reminders = [];
        foreach ((array) $template->getAttribute('reminder_settings') as $key => $value) {
            $reminders[] = ['key' => $key, 'value' => is_array($value) ? implode(',', $value) : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value)];
        }

        return [
            'name' => $template->getAttribute('name'),
            'code' => $template->getAttribute('code'),
            'frequency' => $template->getAttribute('frequency')->value,
            'description' => $template->getAttribute('description'),
            'due_rule' => $template->getAttribute('due_rule') ?? ['anchor' => null, 'offset' => null, 'unit' => null],
            'fields' => $template->fields->map(fn ($f): array => [
                'key' => $f->getAttribute('key'), 'label' => $f->getAttribute('label'),
                'type' => $f->getAttribute('type')->value, 'options' => $f->getAttribute('options') ?? [],
                'required' => (bool) $f->getAttribute('required'),
            ])->all(),
            'stages' => $template->stages->map(fn ($s): array => [
                'name' => $s->getAttribute('name'), 'offset_days' => $s->getAttribute('offset_days'),
                'is_filing' => (bool) $s->getAttribute('is_filing'),
                'awaits_client' => $s->getAttribute('awaits_client')?->value,
            ])->all(),
            'documents' => $template->documents->map(fn ($d): array => [
                'document_type' => $d->getAttribute('document_type'), 'label' => $d->getAttribute('label'),
                'required' => (bool) $d->getAttribute('required'),
            ])->all(),
            'reminders' => $reminders,
        ];
    }
}
