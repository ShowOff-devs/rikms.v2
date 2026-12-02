<?php

$safeDevelopmentEnvironment = in_array(env('APP_ENV'), ['local', 'testing'], true);
$publicSupportEmail = trim((string) env('RIKMS_SUPPORT_EMAIL', ''));
$turnstileEnabled = filter_var(env('TURNSTILE_ENABLED', false), FILTER_VALIDATE_BOOL);
$turnstileHostnames = array_values(array_filter(array_map(
    static fn (string $hostname): string => strtolower(rtrim(trim($hostname), '.')),
    explode(',', (string) env('TURNSTILE_EXPECTED_HOSTNAMES', '')),
)));

return [
    'turnstile' => [
        'enabled' => $turnstileEnabled,
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
        'timeout_seconds' => (float) env('TURNSTILE_TIMEOUT_SECONDS', 3),
        'expected_hostnames' => $turnstileHostnames,
        'actions' => [
            'public_access_request' => 'public_access_request',
            'public_contact' => 'public_contact',
            'agency_login' => 'agency_login',
            'super_admin_login' => 'super_admin_login',
            'password_reset' => 'password_reset',
        ],
    ],

    'dev_seed_accounts' => [
        'enabled' => $safeDevelopmentEnvironment
            && filter_var(env('RIKMS_ALLOW_DEV_SEED_ACCOUNTS', false), FILTER_VALIDATE_BOOL),
        'super_admin_auth_code' => $safeDevelopmentEnvironment
            ? env('RIKMS_DEV_SUPER_ADMIN_AUTH_CODE')
            : null,
    ],

    'public_access_requests' => [
        'enabled' => (bool) env('PUBLIC_ACCESS_REQUESTS_ENABLED', true),
        'limits' => [
            'per_minute' => (int) env('PUBLIC_ACCESS_REQUEST_LIMIT_PER_MINUTE', 5),
            'per_hour' => (int) env('PUBLIC_ACCESS_REQUEST_LIMIT_PER_HOUR', 20),
            'email_per_hour' => (int) env('PUBLIC_ACCESS_REQUEST_EMAIL_LIMIT_PER_HOUR', 3),
        ],
        'active_duplicate_statuses' => [
            'pending',
        ],
        'captcha' => [
            'enabled' => $turnstileEnabled,
            'frontend_enabled' => $turnstileEnabled,
            'provider' => 'turnstile',
            'site_key' => env('TURNSTILE_SITE_KEY'),
            'secret_key' => env('TURNSTILE_SECRET_KEY'),
            'timeout_seconds' => (float) env('TURNSTILE_TIMEOUT_SECONDS', 3),
            'allowed_hostnames' => $turnstileHostnames,
            'expected_action' => 'public_access_request',
        ],
    ],

    'public_contact' => [
        'enabled' => $publicSupportEmail !== ''
            && filter_var(env('PUBLIC_CONTACT_ENABLED', true), FILTER_VALIDATE_BOOL),
        'support_email' => $publicSupportEmail,
        'limits' => [
            'submissions_per_ten_minutes' => (int) env('PUBLIC_CONTACT_LIMIT_PER_TEN_MINUTES', 5),
        ],
        'captcha' => [
            'enabled' => $turnstileEnabled,
            'frontend_enabled' => $turnstileEnabled,
            'provider' => 'turnstile',
            'site_key' => env('TURNSTILE_SITE_KEY'),
            'secret_key' => env('TURNSTILE_SECRET_KEY'),
            'timeout_seconds' => (float) env('TURNSTILE_TIMEOUT_SECONDS', 3),
            'allowed_hostnames' => $turnstileHostnames,
            'expected_action' => 'public_contact',
        ],
    ],

    'security' => [
        'log_level' => env('LOG_LEVEL', 'debug'),
        'dev_seed_accounts_requested' => filter_var(env('RIKMS_ALLOW_DEV_SEED_ACCOUNTS', false), FILTER_VALIDATE_BOOL),
        'force_super_admin_mfa' => (bool) env('RIKMS_FORCE_SUPER_ADMIN_MFA', true),
        'public_api_per_minute' => (int) env('PUBLIC_API_LIMIT_PER_MINUTE', 60),
        'public_downloads_per_minute' => (int) env('PUBLIC_DOWNLOAD_LIMIT_PER_MINUTE', 20),
        'approved_access_per_minute' => (int) env('APPROVED_ACCESS_LIMIT_PER_MINUTE', 10),
    ],

    'public_cache' => [
        'list_ttl_seconds' => (int) env('PUBLIC_CACHE_LIST_TTL_SECONDS', 60),
        'summary_ttl_seconds' => (int) env('PUBLIC_CACHE_SUMMARY_TTL_SECONDS', 300),
        'agency_ttl_seconds' => (int) env('PUBLIC_CACHE_AGENCY_TTL_SECONDS', 300),
    ],

    'scheduled_notifications' => [
        'enabled' => filter_var(env('SCHEDULED_AGENCY_EMAILS_ENABLED', true), FILTER_VALIDATE_BOOL),
        'timezone' => env('SCHEDULED_AGENCY_EMAILS_TIMEZONE', 'Asia/Manila'),
        'weekly_digest' => [
            'day' => (int) env('WEEKLY_DIGEST_DAY', 1),
            'time' => env('WEEKLY_DIGEST_TIME', '08:00'),
        ],
        'monthly_analytics' => [
            'day' => (int) env('MONTHLY_ANALYTICS_DAY', 1),
            'time' => env('MONTHLY_ANALYTICS_TIME', '08:00'),
        ],
    ],

    'runtime' => [
        'heartbeat_stale_after_seconds' => (int) env('RUNTIME_HEARTBEAT_STALE_AFTER_SECONDS', 300),
        'scheduler_heartbeat_cache_key' => 'rikms:runtime:scheduler-heartbeat',
        'worker_heartbeat_cache_key' => 'rikms:runtime:worker-heartbeat',
    ],

    'pdf_jobs' => [
        'reconciliation_execution_enabled' => filter_var(env('PDF_JOB_RECONCILIATION_EXECUTION_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],

    'ai_processing' => [
        'trigger_per_user_minute' => (int) env('AI_PROCESSING_TRIGGER_PER_USER_MINUTE', 3),
        'trigger_per_agency_minute' => (int) env('AI_PROCESSING_TRIGGER_PER_AGENCY_MINUTE', 10),
        'trigger_per_research_hour' => (int) env('AI_PROCESSING_TRIGGER_PER_RESEARCH_HOUR', 6),
        'stalled_after_seconds' => (int) env('AI_PROCESSING_STALLED_AFTER_SECONDS', 1800),
    ],

    'agency_rate_limits' => [
        'document-upload' => ['user' => (int) env('AGENCY_DOCUMENT_UPLOAD_USER_PER_MINUTE', 12), 'agency' => (int) env('AGENCY_DOCUMENT_UPLOAD_AGENCY_PER_MINUTE', 40), 'resource' => (int) env('AGENCY_DOCUMENT_UPLOAD_RESEARCH_PER_MINUTE', 15)],
        'image-upload' => ['user' => (int) env('AGENCY_IMAGE_UPLOAD_USER_PER_MINUTE', 6), 'agency' => (int) env('AGENCY_IMAGE_UPLOAD_AGENCY_PER_MINUTE', 20)],
        'analytics' => ['user' => (int) env('AGENCY_ANALYTICS_USER_PER_MINUTE', 60), 'agency' => (int) env('AGENCY_ANALYTICS_AGENCY_PER_MINUTE', 180)],
        'export' => ['user' => (int) env('AGENCY_EXPORT_USER_PER_MINUTE', 6), 'agency' => (int) env('AGENCY_EXPORT_AGENCY_PER_MINUTE', 24)],
        'access-decision' => ['user' => (int) env('AGENCY_ACCESS_DECISION_USER_PER_MINUTE', 20), 'agency' => (int) env('AGENCY_ACCESS_DECISION_AGENCY_PER_MINUTE', 60), 'resource' => (int) env('AGENCY_ACCESS_DECISION_REQUEST_PER_MINUTE', 8)],
    ],

    'uploads' => [
        'in_flight_global' => (int) env('AGENCY_UPLOAD_IN_FLIGHT_GLOBAL', 8),
        'in_flight_per_agency' => (int) env('AGENCY_UPLOAD_IN_FLIGHT_PER_AGENCY', 2),
        'in_flight_retry_after' => (int) env('AGENCY_UPLOAD_IN_FLIGHT_RETRY_AFTER', 10),
        'image_max_kib' => (int) env('AGENCY_IMAGE_MAX_KIB', 2048),
        'image_max_dimension' => (int) env('AGENCY_IMAGE_MAX_DIMENSION', 2048),
        'image_max_pixels' => (int) env('AGENCY_IMAGE_MAX_PIXELS', 3000000),
        'quarantine_disk' => env('UPLOAD_QUARANTINE_DISK', 'upload_quarantine'),
        'storage_disk' => env('UPLOAD_STORAGE_DISK', 'private_uploads'),
        'malware_scanner' => env('MALWARE_SCANNER', 'none'),
        'clamav_host' => env('CLAMAV_HOST'),
        'clamav_port' => (int) env('CLAMAV_PORT', 0),
        'clamav_timeout_seconds' => (float) env('CLAMAV_TIMEOUT_SECONDS', 0),
        'clamav_stream_max_length_mb' => (int) env('CLAMAV_STREAM_MAX_LENGTH_MB', 100),
        'quarantine_prefix' => env('UPLOAD_QUARANTINE_PREFIX', 'research/quarantine'),
        'scan_temp_directory' => env('UPLOAD_SCAN_TEMP_DIRECTORY', sys_get_temp_dir()),
        'scan_temp_min_free_mb' => (int) env('UPLOAD_SCAN_TEMP_MIN_FREE_MB', 64),
        'scan_read_timeout_seconds' => (float) env('UPLOAD_SCAN_READ_TIMEOUT_SECONDS', 120),
        'pdf_max_text_chars' => (int) env('AI_PDF_MAX_TEXT_CHARS', 200000),
        'agency_quota_mb' => (int) env('UPLOAD_AGENCY_QUOTA_MB', 10240),
        'reconciliation_repair_enabled' => filter_var(env('STORAGE_RECONCILIATION_REPAIR_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],
];
