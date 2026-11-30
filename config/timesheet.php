<?php

declare(strict_types=1);

return [
    'user_model' => null,
    'user_key_type' => 'integer',
    'guard' => null,
    'panel_id' => null,
    'permission_driver' => 'gate',
    'timezone' => 'UTC',
    'week_starts_on' => 1,
    'features' => [
        'timer' => true,
        'manual' => true,
        'approval' => true,
        'export' => true,
        'dashboard' => true,
    ],
    'permissions' => [
        'record' => 'timesheet.record',
        'manage' => 'timesheet.manage',
        'approve' => 'timesheet.approve',
        'reopen' => 'timesheet.reopen',
        'reports' => 'timesheet.reports',
        'export' => 'timesheet.export',
    ],
    'export_limits' => [
        'max_days' => 366,
        'max_rows' => 10000,
        'pdf_max_rows' => 1000,
    ],
    'write_limits' => [
        'attempts' => 120,
        'decay_seconds' => 60,
    ],
];
