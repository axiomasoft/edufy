<?php

declare(strict_types=1);

return [
    'driver' => env('MESSENGER_DRIVER'),

    // Снятие релизного гейта: true когда подключён Chatom-драйвер (см. P10.9).
    'release_gate_lifted' => env('MESSENGER_DRIVER') === 'chatom',
];
