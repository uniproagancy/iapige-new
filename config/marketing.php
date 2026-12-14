<?php

return [
    // Additive feature: activate only after migration and owner approval.
    'enabled' => env('IAPI_MARKETING_ENABLED', false),
    'refresh_enabled' => env('IAPI_MARKETING_META_REFRESH', false),
    // Explicit account allowlist, never an asset ID supplied by a browser.
    'accounts' => array_values(array_filter(array_map('trim', explode(',', (string) env('IAPI_MARKETING_META_ACCOUNTS', '604783428196041,924585735239858'))))),
    'secondary_account'=>'924585735239858',
    'secondary_page'=>'103447072710661',
    'secondary_pixel'=>env('IAPI_MARKETING_META_IAPI_PIXEL','1280014533998229'),
    'secondary_metadata_limit'=>250,
    'token_file' => env('IAPI_MARKETING_META_TOKEN_FILE', '/home/unipro/.iapi-marketing-meta-read-token'),
    'api_version' => env('IAPI_MARKETING_META_API_VERSION', 'v26.0'),
    'max_pages' => 200,
    'lookback_days' => 7,
    'touch_days' => 30,
    // Earlier explicitly authorized simulated QA order: exclude only this known ID/number.
    'excluded_orders' => ['IAPI-261211-03701'],
];
