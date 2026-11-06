<?php

declare(strict_types=1);

return [
    // Explicit opt-in for isolated qualification. This is not deployment admission.
    'auth_enabled' => env('STUDENT_AUTH_ENABLED', false),
    'identity_url' => env('STUDENT_IDENTITY_URL'),
    'identity_service_credential' => env('STUDENT_IDENTITY_SERVICE_CREDENTIAL'),
];
