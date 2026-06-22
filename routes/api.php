<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\SessionTaskController;
use Illuminate\Support\Facades\Route;

// Все ручки задач сессии требуют аутентифицированного ученика-владельца сессии.
// Владение проверяется внутри контроллера: гость -> 401 (auth), чужая сессия -> 403.
Route::middleware('auth')
    ->prefix('v1/sessions/{session}')
    ->group(function (): void {
        Route::post('tasks', [SessionTaskController::class, 'store']);
        Route::patch('tasks/{task}', [SessionTaskController::class, 'update']);
    });
