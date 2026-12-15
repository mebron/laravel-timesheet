<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Services\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Mebron\Timesheet\Filament\Resources\Services\ClientServiceResource;

final class ListClientServices extends ListRecords
{
    protected static string $resource = ClientServiceResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->visible(fn (): bool => ClientServiceResource::canCreate())];
    }
}
