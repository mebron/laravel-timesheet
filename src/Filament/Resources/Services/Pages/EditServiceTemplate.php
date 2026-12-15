<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Services\Pages;

use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Mebron\Timesheet\Filament\Resources\Services\Pages\Concerns\SavesServiceTemplates;
use Mebron\Timesheet\Filament\Resources\Services\ServiceTemplateResource;
use Mebron\Timesheet\Models\Services\ServiceTemplate;

final class EditServiceTemplate extends EditRecord
{
    use SavesServiceTemplates;

    protected static string $resource = ServiceTemplateResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        return $record instanceof ServiceTemplate ? ServiceTemplateResource::toFormState($record) : $data;
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->saveTemplate($record instanceof ServiceTemplate ? $record : null, $data);
    }
}
