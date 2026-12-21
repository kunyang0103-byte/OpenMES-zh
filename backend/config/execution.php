<?php

return [
    'default_ui' => env('MES_UI_DEFAULT', 'mes'),
    'erp_sync_enabled' => env('MES_ERP_SYNC_ENABLED', true),
    'erp_sync_interval_minutes' => env('MES_ERP_SYNC_INTERVAL_MINUTES', 5),
    'erp_read_feeds' => [
        'inventory' => env('MES_ERP_INVENTORY_READ_URL'),
        'receiving' => env('MES_ERP_RECEIVING_READ_URL'),
        'material_dispatch' => env('MES_ERP_DISPATCH_READ_URL'),
        'finished_outbound' => env('MES_ERP_OUTBOUND_READ_URL'),
    ],
    'erp_snapshot_url' => env('MES_ERP_READ_URL'),
    'erp_dispatch_read_file' => env('MES_ERP_DISPATCH_READ_FILE'),
    'erp_read_allowed_http_hosts' => array_values(array_unique(array_filter(
        array_map('trim', explode(',', strtolower((string) env('MES_ERP_READ_ALLOWED_HTTP_HOSTS', '')))),
        fn ($host) => filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false,
    ))),
    'erp_read_token' => env('MES_ERP_READ_TOKEN'),
    'erp_read_tenant' => env('MES_ERP_READ_TENANT'),
    'erp_snapshot_max_age_hours' => env('MES_ERP_SNAPSHOT_MAX_AGE_HOURS', 24),
    'erp_dispatch_push_url' => env('MES_ERP_DISPATCH_PUSH_URL'),
    'erp_dispatch_push_api_key' => env('MES_ERP_DISPATCH_PUSH_API_KEY'),
    'erp_dispatch_push_token' => env('MES_ERP_DISPATCH_PUSH_TOKEN'),
    'local_training_product' => env('MES_LOCAL_TRAINING_PRODUCT'),
    // Set only on an isolated rehearsal deployment. Test results retain their simulation source.
    'preview_training_product' => env('MES_PREVIEW_TRAINING_PRODUCT'),
];
