<?php

declare(strict_types=1);

return [
    'description' => 'Publish Timesheet configuration and show host setup steps',
    'next' => 'Finish setup in the host application.',
    'identity' => 'Review config/timesheet.php and define the host Gate abilities.',
    'migrate' => 'After creating the host user table, run php artisan migrate.',
    'panel' => 'For Filament, register TimesheetPlugin on the selected panel and publish Filament assets.',
];
