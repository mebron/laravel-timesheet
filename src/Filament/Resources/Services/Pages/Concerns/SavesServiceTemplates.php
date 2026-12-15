<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Services\Pages\Concerns;

use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Data\Services\TemplateData;
use Mebron\Timesheet\Filament\Resources\Services\ServiceTemplateResource;
use Mebron\Timesheet\Models\Services\ServiceTemplate;
use Mebron\Timesheet\Services\ClientServices\TemplateService;

trait SavesServiceTemplates
{
    /** @param array<string, mixed> $data */
    protected function saveTemplate(?ServiceTemplate $record, array $data): ServiceTemplate
    {
        $id = $record === null ? null : (int) $record->getKey();

        try {
            $input = ServiceTemplateResource::toTemplateInput($data, (bool) $record?->getAttribute('is_custom'));

            return app(TemplateService::class)->save(
                ServiceTemplateResource::actor(), $id, TemplateData::fromArray($input, $id),
            );
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages($this->formErrors($exception));
        }
    }

    /**
     * Maps service error keys onto form state paths, translating repeater positions to item keys.
     *
     * @return array<string, list<string>>
     */
    private function formErrors(ValidationException $exception): array
    {
        $messages = [];

        foreach ($exception->errors() as $key => $errors) {
            $segments = explode('.', $key);

            if ($segments[0] === 'reminder_settings') {
                $segments = ['reminders'];
            } elseif (in_array($segments[0], ['fields', 'stages', 'documents'], true) && isset($segments[1]) && ctype_digit($segments[1])) {
                $itemKeys = array_keys((array) ($this->data[$segments[0]] ?? []));
                $segments[1] = (string) ($itemKeys[(int) $segments[1]] ?? $segments[1]);
            }

            $messages['data.'.implode('.', $segments)] = $errors;
        }

        return $messages;
    }
}
