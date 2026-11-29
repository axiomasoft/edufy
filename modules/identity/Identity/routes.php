<?php

declare(strict_types=1);

use Identity\Presentation\Http\DocumentationController;
use Identity\Presentation\Http\IdentityAuthResponse;
use Identity\Presentation\Http\IdentityLoginController;
use Identity\Presentation\Http\IdentityLoginCsrf;
use Identity\Presentation\Http\ReviewerRelayController;
use Identity\Presentation\Internal\IdentityWireController;
use Illuminate\Support\Facades\Route;

Route::middleware([IdentityAuthResponse::class, 'web', IdentityLoginCsrf::class])->prefix('documentation')->group(function (): void {
    Route::get('login', [DocumentationController::class, 'form']);
    Route::post('login', [DocumentationController::class, 'login']);
    Route::get('logout', [DocumentationController::class, 'logoutForm']);
    Route::post('logout', [DocumentationController::class, 'logout']);
    Route::get('{path?}', [DocumentationController::class, 'show'])->where('path', '.*');
});

Route::middleware([IdentityAuthResponse::class, ReviewerRelayController::class, 'web', IdentityLoginCsrf::class])->group(function (): void {
    Route::get('/identity/csrf', [IdentityLoginController::class, 'csrf']);
    Route::post('/identity/login', [IdentityLoginController::class, 'login']);
    Route::post('/identity/logout', [IdentityLoginController::class, 'logout']);
    Route::get('/identity/session', [IdentityLoginController::class, 'session']);
    // The existing session cache lease also fences Laravel's final session save after outbound IO.
    // It holds no SQL transaction/row lock during the network call. The 30s lease is unchanged; a queued peer waits up
    // to 10s (above the 8s sensitive owner budget) instead of failing with a lock timeout before its reference is saved.
    Route::post('/identity/government/vetting/approve', [ReviewerRelayController::class, 'approve'])->block(30, 10);
    Route::post('/identity/government/vetting/approval-status', [ReviewerRelayController::class, 'status'])->block(30, 10);
});

Route::middleware([IdentityAuthResponse::class, 'web', IdentityLoginCsrf::class])->post('/internal/v1/principals/exchange', IdentityWireController::class);

Route::middleware(IdentityAuthResponse::class)->post('/internal/v1/principals/validate', IdentityWireController::class);
Route::post('/internal/v1/contacts/resolve', IdentityWireController::class);

// PLAN2.P4.3 consolidated identity operations (legacy consumer mirrors retired in U10, ADR-007).
Route::post('/internal/v1/principal/resolve', IdentityWireController::class);
Route::post('/internal/v1/guardianship/read', IdentityWireController::class);
Route::post('/internal/v1/consent/{operation}', IdentityWireController::class)
    ->whereIn('operation', ['read', 'grant', 'revoke']);
Route::post('/internal/v1/global-grants/{operation}', IdentityWireController::class)
    ->whereIn('operation', ['evaluate', 'holders']);
