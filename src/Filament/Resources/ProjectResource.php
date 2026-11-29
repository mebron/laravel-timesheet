<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources;

use Filament\Forms\Components\Select;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Mebron\Timesheet\Filament\Resources\Pages\ListProjects;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Models\Project;
use Mebron\Timesheet\Services\MasterDataService;

/** @extends MasterResource<Project> */
final class ProjectResource extends MasterResource
{
    protected static ?string $model = Project::class;

    protected static ?string $slug = 'timesheet/projects';

    protected static function nameKey(): string
    {
        return 'project';
    }

    public static function getPages(): array
    {
        return ['index' => ListProjects::route('/')];
    }

    protected static function fields(): array
    {
        return [
            Select::make('client_id')->label(__('timesheet::ui.client'))->required()->searchable()
                ->getSearchResultsUsing(function (string $search): array {
                    self::actor();

                    return Client::query()->whereNull('archived_at')->whereLike('name', '%'.$search.'%')
                        ->orderBy('name')->limit(30)->pluck('name', 'id')->all();
                })
                ->getOptionLabelUsing(function (mixed $value): ?string {
                    self::actor();
                    $name = Client::query()->whereKey($value)->value('name');

                    return is_string($name) ? $name : null;
                }),
            ...parent::fields(),
        ];
    }

    protected static function persist(Authenticatable $actor, ?Model $record, array $data): void
    {
        app(MasterDataService::class)->saveProject(
            $actor,
            $record === null ? null : (int) $record->getKey(),
            (int) $data['client_id'],
            (string) $data['name'],
            (string) $data['code'],
        );
    }
}
