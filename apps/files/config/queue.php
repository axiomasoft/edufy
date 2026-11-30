<?php

declare(strict_types=1);

use Files\Infrastructure\Vaulter\VaulterQueueHandler;

return [
    'central_jobs' => [VaulterQueueHandler::class.'@call'],
    'connections' => [
        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 180),
            'after_commit' => false,
        ],
    ],
];
