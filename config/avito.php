<?php

return [
    'search_url' => env('AVITO_APP_SEARCH_URL'),
    'api_key' => env('AVITO_APP_API_KEY'),
    'api_version' => (int) env('AVITO_APP_API_VERSION', 11),
    'context' => env('AVITO_APP_CONTEXT', 'H4sIAAAAAAAA_wEtANL_YToxOntzOjg6ImZyb21QYWdlIjtzOjE2OiJzZWFyY2hGb3JtV2lkZ2V0Ijt9F_yIfi0AAAA'),
    'location_id' => env('AVITO_APP_LOCATION_ID', 648760),
    'page' => env('AVITO_APP_PAGE', 1),
    'request_delay_min_ms' => (int) env('AVITO_REQUEST_DELAY_MIN_MS', 15000),
    'request_delay_max_ms' => (int) env('AVITO_REQUEST_DELAY_MAX_MS', 30000),
    'skip_employer_types' => array_values(array_filter(array_map(
        static fn ($type): string => trim((string) $type),
        explode(',', (string) env('AVITO_SKIP_EMPLOYER_TYPES', 'Посредник'))
    ), static fn ($type): bool => $type !== '')),

    // Публичный ключ мобильного API: добывается автоматически и ротируется.
    // Регламент и диагностика — docs/avito-client-key.md.
    'collection' => [
        'max_pages_per_slice' => (int) env('AVITO_MAX_PAGES_PER_SLICE', 30),
        'pages_per_job' => max(1, (int) env('AVITO_PAGES_PER_JOB', 5)),
    ],

    'gateways' => [
        'cooldown_403_seconds' => (int) env('AVITO_GATEWAY_COOLDOWN_403', 1800),
        'cooldown_429_seconds' => (int) env('AVITO_GATEWAY_COOLDOWN_429', 3600),
        'cooldown_network_seconds' => (int) env('AVITO_GATEWAY_COOLDOWN_NETWORK', 120),
        'all_blocked_pause_seconds' => (int) env('AVITO_GATEWAY_ALL_BLOCKED_PAUSE', 300),
        'rate_limit_pause_seconds' => (int) env('AVITO_RATE_LIMIT_PAUSE_SECONDS', 300),
        'pause_max_inline_wait_seconds' => (int) env('AVITO_PAUSE_MAX_INLINE_WAIT', 330),
    ],

    'proxy_ip' => [
        'enabled' => (bool) env('AVITO_PROXY_IP_CHECK_ENABLED', false),
        'url' => env('AVITO_PROXY_IP_CHECK_URL', 'https://api.ipify.org,https://icanhazip.com'),
        'timeout_seconds' => (int) env('AVITO_PROXY_IP_CHECK_TIMEOUT', 10),
        'check_ttl_seconds' => (int) env('AVITO_PROXY_IP_CHECK_TTL', 0),
    ],

    'mobile_api' => [
        'host' => env('AVITO_MOBILE_API_HOST', 'https://app.avito.ru'),
        'app_version' => env('AVITO_MOBILE_APP_VERSION', '2026.101.0'),
        'app_build' => env('AVITO_MOBILE_APP_BUILD', '4686'),
        'max_api_version' => (int) env('AVITO_MOBILE_API_MAX_VERSION', 60),
        'timeout' => (int) env('AVITO_MOBILE_API_TIMEOUT', 30),
        'validation_delay_ms' => (int) env('AVITO_MOBILE_API_VALIDATION_DELAY_MS', 3000),
    ],

    'client_keys' => [
        'auto_refresh' => (bool) env('AVITO_KEY_AUTO_REFRESH', false),
        'apk_url' => env('AVITO_APK_URL', 'https://d.apkpure.net/b/APK/com.avito.android?version=latest'),
        'apk_dir' => env('AVITO_APK_DIR', storage_path('app/private/avito/apk')),
        'apk_via_proxy' => (bool) env('AVITO_APK_VIA_PROXY', false),
        'cache_ttl' => (int) env('AVITO_CLIENT_KEY_TTL', 21600),
        'reject_after_failures' => (int) env('AVITO_CLIENT_KEY_REJECT_AFTER', 3),
        'download_timeout' => (int) env('AVITO_APK_DOWNLOAD_TIMEOUT', 300),
        'max_download_mb' => (int) env('AVITO_APK_MAX_DOWNLOAD_MB', 500),
        'max_scan_mb' => (int) env('AVITO_APK_MAX_SCAN_MB', 384),
        'apk_download_interval' => (int) env('AVITO_APK_DOWNLOAD_INTERVAL', 21600),
        'max_candidates' => (int) env('AVITO_CLIENT_KEY_MAX_CANDIDATES', 300),
        'max_validation_attempts' => (int) env('AVITO_CLIENT_KEY_VALIDATION_ATTEMPTS', 40),
        // Проверка ключа отдельным запросом перед ручной серией. В очереди
        // ключ проверяется только по факту ответа API (200/403/400).
        'check_per_batch' => (bool) env('AVITO_KEY_CHECK_PER_BATCH', false),
        // Полный пере-поиск ключа на старте серии вместо перепроверки.
        'refresh_per_batch' => (bool) env('AVITO_KEY_REFRESH_PER_BATCH', false),
        'keep_downloaded_apk' => (bool) env('AVITO_APK_KEEP_DOWNLOADED', true),
        'mobile_web_url' => env('AVITO_MOBILE_WEB_URL', 'https://m.avito.ru/'),
    ],
];
