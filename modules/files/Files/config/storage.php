<?php

declare(strict_types=1);

return [
    'driver' => env('FILES_STORAGE_DRIVER', 'local'),
    'disk' => env('FILES_STORAGE_DISK', 'files'),
    'local_root' => env('FILES_STORAGE_LOCAL_ROOT', storage_path('app/files')),
    'accel_redirect' => filter_var(env('FILES_X_ACCEL_REDIRECT', false), FILTER_VALIDATE_BOOLEAN),
    'accel_prefix' => env('FILES_X_ACCEL_PREFIX', '/_internal_files'),

    // Used only after the D01 trigger for S3 is met and the adapter is installed.
    's3' => [
        'bucket' => env('FILES_S3_BUCKET'),
        'region' => env('FILES_S3_REGION'),
        'endpoint' => env('FILES_S3_ENDPOINT'),
        'prefix' => env('FILES_S3_PREFIX', 'files'),
        'use_path_style_endpoint' => filter_var(env('FILES_S3_PATH_STYLE', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'pitr_window_hours' => (int) env('FILES_PITR_WINDOW_HOURS', 168),
    'gc_safety_margin_hours' => (int) env('FILES_GC_SAFETY_MARGIN_HOURS', 48),
    'gc_retention_hours' => (int) env('FILES_GC_RETENTION_HOURS', 240),
];
