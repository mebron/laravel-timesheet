<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Pages;

use Mebron\Timesheet\Filament\Resources\TaskResource;

final class ListTasks extends MasterList
{
    protected static string $resource = TaskResource::class;
}
