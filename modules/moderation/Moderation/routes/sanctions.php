<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Moderation\Presentation\Internal\ModerationWireController;

foreach (['snapshot', 'changes', 'platform-snapshot', 'platform-changes'] as $operation) {
    Route::post('/internal/v1/sanctions/'.$operation, ModerationWireController::class);
}
