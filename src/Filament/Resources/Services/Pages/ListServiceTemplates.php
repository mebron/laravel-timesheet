<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Services\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Mebron\Timesheet\Filament\Resources\Services\ServiceTemplateResource;

final class ListServiceTemplates extends ListRecords
{
    protected static string $resource = ServiceTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
