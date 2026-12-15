<?php

declare(strict_types=1);

return [
    'driver' => env('MESSENGER_DRIVER'),
    'text_journey_enabled' => filter_var(env('MESSENGER_TEXT_JOURNEY_ENABLED', false), FILTER_VALIDATE_BOOL),
    'chatom' => [
        'enabled' => env('MESSENGER_CHATOM_ENABLED', false),
        'bridge_enabled' => filter_var(env('MESSENGER_CHATOM_BRIDGE_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],

    // Снятие релизного гейта: true когда подключён Chatom-драйвер (см. P10.9).
    'release_gate_lifted' => env('MESSENGER_DRIVER') === 'chatom',
];
