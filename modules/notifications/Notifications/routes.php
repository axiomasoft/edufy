<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Notifications\Presentation\Internal\NotificationsWireController;

foreach ([
    '/internal/v1/intents/submit',
    '/internal/v1/intents/status',
] as $path) {
    Route::post($path, NotificationsWireController::class);
}
