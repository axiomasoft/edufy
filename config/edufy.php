<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | ИИ-сессия
    |--------------------------------------------------------------------------
    |
    | ws_url — статичная константа точки входа в realtime-канал сессии. В MVP
    | реальный WS-сервер не поднимается: клиент получает адрес в ответе на старт
    | сессии, само соединение — задача отдельного среза (WS OUT).
    |
    */

    'session' => [
        'ws_url' => env('EDUFY_SESSION_WS_URL', 'wss://rt.edufy.ru/session'),

        // edge_ai_required всегда false в MVP — вычисления на сервере, не на устройстве.
        'edge_ai_required' => false,

        // Карта subject запроса → code дисциплины в edu_disciplines. lsn_lessons.discipline_id и
        // ai_sessions.discipline_id — NOT NULL, поэтому при старте сессии дисциплину обязательно
        // нужно разрешить по предмету. В MVP единственный предмет — математика.
        'subject_disciplines' => [
            'mathematics' => 'mathematics',
        ],
    ],

];
