<?php

declare(strict_types=1);

return [
    // Explicit local/testing opt-in. Production/staging remain blocked pending acceptance and complete backfill.
    'offline_only' => env('GOVERNMENT_SCHOOL_FACTS_OFFLINE_ONLY', false),
];
