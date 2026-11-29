<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

it('publishes only configuration and preserves host changes when run again', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'ts-');
    unlink($file);
    $group = ServiceProvider::$publishGroups['timesheet-config'];
    $source = dirname(__DIR__, 2).'/config/timesheet.php';
    ServiceProvider::$publishGroups['timesheet-config'] = [$source => $file];

    try {
        expect(Artisan::call('timesheet:install'))->toBe(0)
            ->and(Artisan::output())->toContain('php artisan migrate')
            ->and(file_get_contents($file))->toBe(file_get_contents($source))
            ->and(Schema::hasTable('timesheet_clients'))->toBeFalse();

        $custom = "<?php return ['timezone' => 'Europe/London'];";
        file_put_contents($file, $custom);
        expect(Artisan::call('timesheet:install'))->toBe(0)
            ->and(file_get_contents($file))->toBe($custom);
    } finally {
        ServiceProvider::$publishGroups['timesheet-config'] = $group;
        if (is_file($file)) {
            unlink($file);
        }
    }
});
