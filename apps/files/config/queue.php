<?php

declare(strict_types=1);

use Files\Infrastructure\Vaulter\Ai\SatelliteQueueHandler;
use Files\Infrastructure\Vaulter\VaulterQueueHandler;

$database = [
    'driver' => 'database',
    'connection' => env('DB_QUEUE_CONNECTION'),
    'table' => env('DB_QUEUE_TABLE', 'jobs'),
    'queue' => env('DB_QUEUE', 'default'),
    'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 180),
    'after_commit' => false,
];

return [
    'central_jobs' => [VaulterQueueHandler::class.'@call', SatelliteQueueHandler::class.'@call'],
    'connections' => [
        'database' => $database,
        'sheets-commands' => ['driver' => 'files-sheets-recovery', 'queue' => 'sheets-exchange'] + $database,
        'sheets-exchange' => ['queue' => 'sheets-exchange'] + $database,
        'vaulter-exchange' => ['queue' => 'vaulter-exchange'] + $database,
        'office-agent' => ['queue' => 'office-agent'] + $database,
    ],
];
