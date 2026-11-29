<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Mebron\Timesheet\Filament\Resources\Pages\ListClients;
use Mebron\Timesheet\Models\Client;
use Mebron\Timesheet\Services\MasterDataService;

/** @extends MasterResource<Client> */
final class ClientResource extends MasterResource
{
    protected static ?string $model = Client::class;

    protected static ?string $slug = 'timesheet/clients';

    protected static function nameKey(): string
    {
        return 'client';
    }

    public static function getPages(): array
    {
        return ['index' => ListClients::route('/')];
    }

    protected static function persist(Authenticatable $actor, ?Model $record, array $data): void
    {
        app(MasterDataService::class)->saveClient(
            $actor,
            $record === null ? null : (int) $record->getKey(),
            (string) $data['name'],
            (string) $data['code'],
        );
    }
}
