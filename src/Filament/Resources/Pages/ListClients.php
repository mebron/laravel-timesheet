<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Pages;

use Mebron\Timesheet\Filament\Resources\ClientResource;

final class ListClients extends MasterList
{
    protected static string $resource = ClientResource::class;
}
