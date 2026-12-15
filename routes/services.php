<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Mebron\Timesheet\Http\Controllers\ServiceFileController;

$guard = config('timesheet.guard') ?? config('auth.defaults.guard');

Route::middleware(['web', 'signed', 'auth:'.$guard])
    ->get('timesheet/services/files/{kind}/{id}', ServiceFileController::class)
    ->where('kind', 'document|deliverable')
    ->name('timesheet.services.file');
