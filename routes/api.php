<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\ConsentController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
|
| Все эндпоинты требуют аутентифицированного пользователя (auth-сессия).
| Доступ к согласиям конкретного ученика дополнительно гейтит GuardianGuard
| внутри контроллера: связь родитель↔ученик, а не просто залогиненность.
|
*/

Route::middleware('auth')->prefix('v1')->group(function (): void {
    Route::get('students/{student}/consents', [ConsentController::class, 'index']);
    Route::post('students/{student}/consents', [ConsentController::class, 'store']);
});
