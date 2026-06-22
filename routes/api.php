<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\SessionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
|
| Sanctum в проекте не подключён — API ходит под тем же session/web-гардом,
| что и панель (middleware web + auth). Поэтому api-группа явно навешивает
| web-стек: сессия и CSRF работают, в тестах достаточно actingAs($user).
|
*/

Route::prefix('v1')
    ->middleware(['web', 'auth'])
    ->group(function (): void {
        Route::post('sessions', [SessionController::class, 'store'])->name('api.v1.sessions.store');
    });
