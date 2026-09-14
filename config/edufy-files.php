<?php

declare(strict_types=1);

return [
    'scanner' => [
        // Отсутствие драйвера — безопасный дефолт: UploadFile оставляет статус pending.
        'skipped_reason' => env(key: 'EDUFY_FILES_SKIPPED_REASON'),
    ],
];
