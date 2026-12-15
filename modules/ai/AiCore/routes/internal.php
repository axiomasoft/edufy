<?php

declare(strict_types=1);

use AiCore\Presentation\Internal\AiWireController;
use Illuminate\Support\Facades\Route;

foreach (['/internal/v1/runs/request', '/internal/v1/runs/read', '/internal/v1/run-events/read', '/internal/v1/runs/decide', '/internal/v1/agents/read', '/internal/v1/crisis-detection-parser/parse', '/internal/v1/chat-transcript/authority', '/internal/v1/artifacts/visibility'] as $path) {
    Route::post($path, AiWireController::class);
}
