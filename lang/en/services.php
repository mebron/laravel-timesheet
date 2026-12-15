<?php

declare(strict_types=1);

return [
    'reminders' => [
        'action' => 'Open',
        'none' => 'none',
        'due_approaching' => [
            'title' => ':service for :client is due in :days days',
            'body' => ':service for :client (:period) is due on :due.',
        ],
        'due_missed' => [
            'title' => 'Overdue: :service for :client',
            'body' => ':service for :client (:period) was due on :due and is :days day(s) overdue.',
        ],
        'stage_stale' => [
            'title' => 'Stage not updated: :stage',
            'body' => 'The stage ":stage" of :service for :client (:period) was planned for :date and has no actual date yet.',
        ],
        'client_info_pending' => [
            'title' => 'Waiting on :client for :service',
            'body' => ':client has not provided the information requested for :service (:period) for :days days.',
        ],
        'service_assigned' => [
            'title' => 'Assigned to you: :service for :client',
            'body' => 'You are now responsible for :service for :client.',
        ],
        'closure_requested' => [
            'title' => 'Closure requested: :service for :client',
            'body' => 'Closure was requested for :service for :client (:period). Please review and approve or reject it.',
        ],
        'client_documents_requested' => [
            'title' => 'Documents needed for :service',
            'body' => 'Please provide the following for :service (:period): :documents.',
        ],
        'client_deadline_upcoming' => [
            'title' => ':service is due in :days days',
            'body' => ':service (:period) is due on :due. Documents still outstanding: :documents.',
        ],
        'client_approval_pending' => [
            'title' => 'Draft awaiting your approval: :service',
            'body' => 'The draft ":draft" for :service (:period) is awaiting your approval.',
        ],
        'client_document_expiring' => [
            'title' => 'Documents expiring soon',
            'body' => 'These documents on file for :client expire soon: :documents. Please send renewed copies.',
        ],
        'client_filed' => [
            'title' => 'Filed: :service (:period)',
            'body' => '":deliverable" for :service (:period) has been filed and is ready for you.',
        ],
    ],
];
