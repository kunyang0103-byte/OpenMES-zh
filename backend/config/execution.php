<?php

return [
    'erp_snapshot_url' => env('MES_ERP_READ_URL'),
    'erp_read_token' => env('MES_ERP_READ_TOKEN'),
    'erp_read_tenant' => env('MES_ERP_READ_TENANT'),
    'local_training_product' => env('MES_LOCAL_TRAINING_PRODUCT'),
    // Set only on an isolated rehearsal deployment. Test results retain their simulation source.
    'preview_training_product' => env('MES_PREVIEW_TRAINING_PRODUCT'),
];
