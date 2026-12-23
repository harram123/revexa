<?php

return [
    // External infrastructure is opt-in. Never change an existing .env during deployment.
    'clock_relay_port' => (int) env('CRM_CLOCK_RELAY_PORT', 0),
    'clock_relay_key' => env('CRM_CLOCK_RELAY_KEY', ''),
    'dashboard_history_seconds' => (int) env('CRM_DASHBOARD_HISTORY_SECONDS', 120),
    'slow_request_ms' => (int) env('CRM_SLOW_REQUEST_MS', 1000),
    'performance_sample_percent' => (int) env('CRM_PERFORMANCE_SAMPLE_PERCENT', 10),
    'load_test' => (bool) env('CRM_LOAD_TEST', false),
    'slow_query_ms' => (int) env('CRM_SLOW_QUERY_MS', 250),
    'attendance_web_recovery' => (bool) env('CRM_ATTENDANCE_WEB_RECOVERY', true),
    'attendance_web_batch' => (int) env('CRM_ATTENDANCE_WEB_BATCH', 50),
    'due_reconciliation' => (bool) env('CRM_DUE_RECONCILIATION', true),
    'workforce_projected_reads' => (bool) env('CRM_WORKFORCE_PROJECTED_READS', true),
    // Legacy option retained for compatibility only; attendance never trusts the OS wall clock.
    'trust_ntp_server_clock' => false,
    'calls_enabled' => (bool) env('CRM_CALLS_ENABLED', false),
    'strict_employee_chat' => (bool) env('CRM_STRICT_EMPLOYEE_CHAT', true),
    'hr_department_scope' => (bool) env('CRM_HR_DEPARTMENT_SCOPE', false),
    'mail_queue' => (bool) env('CRM_MAIL_QUEUE', false),
    'scan_uploads' => (bool) env('CRM_SCAN_UPLOADS', false),
    'clamd_socket' => env('CRM_CLAMD_SOCKET'),
    // Only local trusted scanner discovery; explicit configuration takes precedence.
    'clamd_auto_discover' => (bool) env('CRM_CLAMD_AUTO_DISCOVER', true),
    'clamscan_binary' => env('CRM_CLAMSCAN_BINARY'),
    // When no scanner is installed/configured: share freshly encoded raster images only.
    // This is content normalization, not antivirus. Set false for strict scanning of all files.
    'chat_image_fallback' => (bool) env('CRM_CHAT_IMAGE_FALLBACK', env('APP_ENV', 'production') !== 'production'),
    // Explicit local-only exception for avatars when no scanner is configured.
    'profile_photo_allow_unscanned_local' => (bool) env('CRM_PROFILE_PHOTO_ALLOW_UNSCANNED_LOCAL', false),
    'thread_index' => (bool) env('CRM_THREAD_INDEX', false),
    'word_search' => (bool) env('CRM_WORD_SEARCH', false),
    'activity_retention_days' => (int) env('CRM_ACTIVITY_RETENTION_DAYS', 0),
    'deleted_attachment_retention_days' => (int) env('CRM_DELETED_ATTACHMENT_RETENTION_DAYS', 0),
    'image_optimization' => (bool) env('CRM_IMAGE_OPTIMIZATION', true),
];
