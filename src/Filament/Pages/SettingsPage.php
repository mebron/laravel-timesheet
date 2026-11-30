<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Pages;

use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Services\RoleSettingsService;

final class SettingsPage extends AuthorizedPage
{
    protected static ?string $slug = 'timesheet/settings';

    protected string $view = 'timesheet::filament.settings';

    /** @var array<string, mixed> */
    public array $filters = [];

    protected static function capability(): Capability
    {
        return Capability::Manage;
    }

    public static function canAccess(): bool
    {
        return parent::canAccess() && app(RoleSettingsService::class)->supportsRoles();
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('timesheet::ui.settings');
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    public function mount(): void
    {
        $this->actor();
        $this->getSchema('form')?->fill(app(RoleSettingsService::class)->current()->only(['staff_role', 'client_role']));
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('filters')->components([
            Grid::make(['sm' => 2])->schema([
                $this->roleField('staff_role'),
                $this->roleField('client_role'),
            ]),
        ]);
    }

    public function save(): void
    {
        $actor = $this->actor();
        $data = $this->getSchema('form')?->getState() ?? [];

        try {
            app(RoleSettingsService::class)->save($actor, $data['staff_role'] ?? null, $data['client_role'] ?? null);
        } catch (ValidationException $exception) {
            $messages = [];
            foreach ($exception->errors() as $key => $errors) {
                $messages['filters.'.$key] = $errors;
            }

            throw ValidationException::withMessages($messages);
        }

        Notification::make()->success()->title(__('timesheet::ui.settings_saved'))->send();
    }

    private function roleField(string $field): Select
    {
        return Select::make($field)->label(__('timesheet::ui.'.$field))->searchable()->preload()->rules(['nullable', 'string', 'max:255'])
            ->helperText(__('timesheet::ui.'.$field.'_help'))
            ->placeholder(__('timesheet::ui.any_role'))
            ->options(function (): array {
                $this->actor();

                return app(RoleSettingsService::class)->options();
            })
            ->getSearchResultsUsing(function (string $search): array {
                $this->actor();

                return app(RoleSettingsService::class)->options($search);
            })
            ->getOptionLabelUsing(function (string $value): ?string {
                $this->actor();

                return app(RoleSettingsService::class)->options(selected: $value)[$value] ?? null;
            });
    }
}
