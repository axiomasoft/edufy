<?php

declare(strict_types=1);

use AiCore\Presentation\Internal\AiWireController;
use Illuminate\Support\Facades\Route;

foreach (['/internal/v1/runs/request', '/internal/v1/runs/read', '/internal/v1/runs/decide', '/internal/v1/agents/read'] as $path) {
    Route::post($path, AiWireController::class);
}
