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
        'services' => true,
        'client_portal' => true,
    ],
    'permissions' => [
        'record' => 'timesheet.record',
        'manage' => 'timesheet.manage',
        'approve' => 'timesheet.approve',
        'reopen' => 'timesheet.reopen',
        'reports' => 'timesheet.reports',
        'export' => 'timesheet.export',
        'services_manage' => 'timesheet.services.manage',
        'services_work' => 'timesheet.services.work',
        'services_reports' => 'timesheet.services.reports',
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
    'services' => [
        'storage_disk' => 'local',
        'snooze_max_days' => 2,
        // Lifetime of signed file links put into notifications and emails (default 7 days), which clients
        // may open days later. Links rendered in pages are generated per view and stay short-lived.
        'notification_link_ttl_minutes' => 10080,
        'document_types' => [],
        'bindings' => [
            'client_directory' => null,
            'document_store' => null,
            'deliverable_publisher' => null,
        ],
        'reminders' => [
            'due_approaching' => [15, 7, 2],
            'due_missed_repeat_days' => 1,
            'client_info_pending_every' => 3,
            'client_documents_requested_every' => 3,
            'client_deadline_upcoming' => [15, 7],
            'client_approval_pending_every' => 2,
            'client_document_expiring' => [30, 7],
            'document_expiry_enabled' => true,
        ],
    ],
];
