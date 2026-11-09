<?php

declare(strict_types=1);

return [
    'enabled' => env('AI_CHATOM_TRANSCRIPT_ENABLED', false),
    'assistant_ref' => env('AI_CHATOM_ASSISTANT_REF'),
    'community_url' => env('AI_COMMUNITY_URL'),
    'community_credential' => env('AI_COMMUNITY_CREDENTIAL'),
];
