<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Resources\Services\Pages\Concerns;

use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Filament\Resources\Services\ClientServiceResource;

trait RunsServiceActions
{
    /**
     * Runs a service call for a header action: domain errors become danger notifications and
     * validation errors land on the action's form fields (renamed through `$fields`).
     *
     * @param  Closure(): mixed  $operation
     * @param  array<string, string>  $fields  service error key => form field
     */
    protected function runServiceAction(Action $action, Closure $operation, array $fields = []): void
    {
        try {
            $operation();
        } catch (DomainException $exception) {
            ClientServiceResource::notifyDomainError($exception);
            $action->halt();
        } catch (ValidationException $exception) {
            $path = $this->getMountedActionSchema()?->getStatePath();

            if ($path === null || $path === '') {
                Notification::make()->danger()->title($exception->getMessage())->send();
                $action->halt();

                return;
            }

            $messages = [];
            foreach ($exception->errors() as $key => $errors) {
                $messages[$path.'.'.($fields[$key] ?? $key)] = $errors;
            }

            throw ValidationException::withMessages($messages);
        }

        $this->refreshAfterServiceAction();
        Notification::make()->success()->title(ClientServiceResource::t('saved'))->send();
    }

    abstract protected function refreshAfterServiceAction(): void;
}
