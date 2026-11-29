<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Mebron\Timesheet\Filament\Resources\MasterResource;

abstract class MasterList extends ListRecords
{
    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        $resource = static::getResource();

        return is_subclass_of($resource, MasterResource::class) ? [$resource::createAction()] : [];
    }
}
