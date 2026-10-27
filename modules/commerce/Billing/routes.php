<?php

declare(strict_types=1);

use Billing\Presentation\Http\PaymentWebhookController;
use Billing\Presentation\Internal\CommerceWireController;
use Illuminate\Support\Facades\Route;

Route::post('/billing/webhooks/{provider}', PaymentWebhookController::class)
    ->name('billing.webhooks.receive');

// commerce wire operations served so far (contracts/commerce/http/v1/operations.json).
foreach (['reserve', 'capture', 'release', 'renew', 'status'] as $op) {
    Route::post('/internal/v1/reservations/'.$op, CommerceWireController::class);
}
Route::post('/internal/v1/entitlements/check', CommerceWireController::class);
Route::post('/internal/v1/credit-account-resolver/resolve', CommerceWireController::class);
Route::post('/internal/v1/credit-ledger-query/entries-for', CommerceWireController::class);
Route::post('/internal/v1/credit-accounts/resolve', CommerceWireController::class);
Route::post('/internal/v1/ledger/read', CommerceWireController::class);
