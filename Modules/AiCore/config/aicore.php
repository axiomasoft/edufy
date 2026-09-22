<?php

declare(strict_types=1);

return [
    'llm' => [
        'driver' => env('AICORE_LLM_DRIVER'),
    ],
    'voice' => [
        'driver' => env('AICORE_VOICE_DRIVER'),
    ],
];
