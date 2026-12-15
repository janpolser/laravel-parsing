<?php

return [
    'search_url' => env('AVITO_APP_SEARCH_URL'),
    'api_key' => env('AVITO_APP_API_KEY'),
    'context' => env('AVITO_APP_CONTEXT', 'H4sIAAAAAAAA_wEtANL_YToxOntzOjg6ImZyb21QYWdlIjtzOjE2OiJzZWFyY2hGb3JtV2lkZ2V0Ijt9F_yIfi0AAAA'),
    'location_id' => env('AVITO_APP_LOCATION_ID', 648760),
    'page' => env('AVITO_APP_PAGE', 1),
    'request_delay_min_ms' => (int) env('AVITO_REQUEST_DELAY_MIN_MS', 15000),
    'request_delay_max_ms' => (int) env('AVITO_REQUEST_DELAY_MAX_MS', 30000),
    'skip_employer_types' => array_values(array_filter(array_map(
        static fn ($type): string => trim((string) $type),
        explode(',', (string) env('AVITO_SKIP_EMPLOYER_TYPES', 'Посредник'))
    ), static fn ($type): bool => $type !== '')),
];
