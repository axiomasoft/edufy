<?php

declare(strict_types=1);

use Identity\Presentation\Http\IdentityLoginController;
use Identity\Presentation\Http\IdentityLoginCsrf;
use Identity\Presentation\Http\ReviewerRelayController;
use Identity\Presentation\Internal\IdentityWireController;
use Illuminate\Support\Facades\Route;

Route::middleware([ReviewerRelayController::class, 'web', IdentityLoginCsrf::class])->group(function (): void {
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

Route::middleware(['web', IdentityLoginCsrf::class])->post('/internal/v1/principals/exchange', IdentityWireController::class);

Route::post('/internal/v1/principals/validate', IdentityWireController::class);
Route::post('/internal/v1/contacts/resolve', IdentityWireController::class);
Route::post('/internal/v1/consent-service/{operation}', IdentityWireController::class)
    ->whereIn('operation', ['current', 'current-scoped', 'is-granted']);
Route::post('/internal/v1/consent-history/revocations', IdentityWireController::class);
Route::post('/internal/v1/parent-relationship-reader/{operation}', IdentityWireController::class)
    ->whereIn('operation', ['children-among', 'parents-for-students', 'student-ids-for-parent', 'links-parent-to-student']);
Route::post('/internal/v1/student-age-reader/{operation}', IdentityWireController::class)
    ->whereIn('operation', ['is-minor', 'age-band', 'age-years']);
Route::post('/internal/v1/account-reader/{operation}', IdentityWireController::class)
    ->whereIn('operation', ['exists', 'is-platform-administrator', 'notification-recipient-ids']);
Route::post('/internal/v1/platform-administrator-directory/administrator-ids', IdentityWireController::class);

Route::post('/internal/v1/privacy-review-authority/authorize', IdentityWireController::class);

// PLAN2.P4.3 consolidated identity operations (the retired mirrors above are removed in U10).
Route::post('/internal/v1/principal/resolve', IdentityWireController::class);
Route::post('/internal/v1/guardianship/read', IdentityWireController::class);
Route::post('/internal/v1/consent/{operation}', IdentityWireController::class)
    ->whereIn('operation', ['read', 'grant', 'revoke']);
Route::post('/internal/v1/global-grants/{operation}', IdentityWireController::class)
    ->whereIn('operation', ['evaluate', 'holders']);
