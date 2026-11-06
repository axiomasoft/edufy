<?php

declare(strict_types=1);

use App\Auth\AuthController;
use App\Auth\AuthResponses;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

Route::middleware(AuthResponses::class)->group(function (): void {
    Route::get('/', static fn () => view('student::auth'));
    // Deliberately no Laravel CSRF substitution: Identity checks its own token, also in test environments.
    Route::middleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class])->group(function (): void {
        Route::get('/identity/csrf', [AuthController::class, 'csrf']);
        Route::post('/identity/login', [AuthController::class, 'login']);
        Route::get('/identity/session', [AuthController::class, 'session']);
        Route::post('/identity/logout', [AuthController::class, 'logout']);
        Route::post('/student-api/v1/auth/{audience}/exchange', [AuthController::class, 'exchange'])
            ->whereIn('audience', ['community', 'ai']);
        Route::get('/student-api/v1/auth/{audience}', [AuthController::class, 'current'])
            ->whereIn('audience', ['community', 'ai']);
    });
});
