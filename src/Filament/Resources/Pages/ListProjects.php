<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Pages;

use Mebron\Timesheet\Filament\Resources\ProjectResource;

final class ListProjects extends MasterList
{
    protected static string $resource = ProjectResource::class;
}
