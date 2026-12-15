<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Services\Pages;

use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Mebron\Timesheet\Filament\Resources\Services\Pages\Concerns\SavesServiceTemplates;
use Mebron\Timesheet\Filament\Resources\Services\ServiceTemplateResource;

final class CreateServiceTemplate extends CreateRecord
{
    use SavesServiceTemplates;

    protected static string $resource = ServiceTemplateResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        return $this->saveTemplate(null, $data);
    }
}
