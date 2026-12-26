<?php

declare(strict_types=1);

require_once dirname(__DIR__).'/src/Workspace/Core/bootstrap.php';
require_once dirname(__DIR__).'/src/Workspace/Core/AssistedProcessPayloadPolicy.php';

return [
    // Explicit opt-in for isolated qualification. This is not deployment admission.
    'auth_enabled' => env('STUDENT_AUTH_ENABLED', false),
    'workspace_enabled' => env('STUDENT_WORKSPACE_ENABLED', true),
    'workspace_validate_identity' => env('STUDENT_WORKSPACE_VALIDATE_IDENTITY', true),
    'identity_url' => env('STUDENT_IDENTITY_URL'),
    'identity_service_credential' => env('STUDENT_IDENTITY_SERVICE_CREDENTIAL'),
    'ai_url' => env('STUDENT_AI_URL'),
    'ai_service_credential' => env('STUDENT_AI_SERVICE_CREDENTIAL'),
];
