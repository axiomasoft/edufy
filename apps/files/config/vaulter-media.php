<?php

declare(strict_types=1);

return [
    'disk' => env('VAULTER_DISK', 'files'),
    'dedup' => ['scope' => 'tenant'],
    'gc' => ['grace_hours' => 24, 'orphan_grace_hours' => 24],
    'scrub' => ['limit' => 100, 'max_bytes' => null, 'max_seconds' => null],
];
