<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('connects to the selected database engine', function (): void {
    $driver = getenv('TIMESHEET_TEST_DB') ?: 'sqlite';

    expect(DB::connection()->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME))->toBe($driver)
        ->and((int) DB::scalar('select 1'))->toBe(1);
})->group('database');
