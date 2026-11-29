<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Filament\Pages;

use Closure;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Mebron\Timesheet\Enums\Capability;
use Mebron\Timesheet\Filament\TimesheetPlugin;
use Mebron\Timesheet\Services\TimesheetAccess;

abstract class AuthorizedPage extends Page
{
    abstract protected static function capability(): Capability;

    /** @return list<Capability> */
    protected static function capabilities(): array
    {
        return [static::capability()];
    }

    public static function canAccess(): bool
    {
        if (! TimesheetPlugin::isPanelActive(Filament::getCurrentPanel())) {
            return false;
        }

        $actor = Filament::auth()->user();

        if (! $actor instanceof Authenticatable) {
            return false;
        }

        foreach (static::capabilities() as $capability) {
            if (app(TimesheetAccess::class)->allows($actor, $capability)) {
                return true;
            }
        }

        return false;
    }

    protected function actor(): Authenticatable
    {
        abort_unless(static::canAccess(), 403);
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof Authenticatable, 403);

        return $actor;
    }

    /** @param Closure(): mixed $operation */
    protected function validateAction(Closure $operation): void
    {
        try {
            $operation();
        } catch (ValidationException $exception) {
            $path = $this->getMountedActionSchema()?->getStatePath();
            if ($path === null || $path === '') {
                throw $exception;
            }

            $messages = [];
            foreach ($exception->errors() as $key => $errors) {
                $messages[$path.'.'.$key] = $errors;
            }

            throw ValidationException::withMessages($messages);
        }
    }

    public static function getNavigationGroup(): string
    {
        return (string) __('timesheet::ui.group');
    }
}
