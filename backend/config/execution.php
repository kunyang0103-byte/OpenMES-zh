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
    'erp_read_token' => env('MES_ERP_READ_TOKEN'),
    'erp_read_tenant' => env('MES_ERP_READ_TENANT'),
    'erp_snapshot_max_age_hours' => env('MES_ERP_SNAPSHOT_MAX_AGE_HOURS', 24),
    'local_training_product' => env('MES_LOCAL_TRAINING_PRODUCT'),
    // Set only on an isolated rehearsal deployment. Test results retain their simulation source.
    'preview_training_product' => env('MES_PREVIEW_TRAINING_PRODUCT'),
];
