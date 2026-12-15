<?php

declare(strict_types=1);

use Billing\Presentation\Http\PaymentWebhookController;
use Billing\Presentation\Internal\CommerceWireController;
use Illuminate\Support\Facades\Route;

Route::post('/billing/webhooks/{provider}', PaymentWebhookController::class)
    ->name('billing.webhooks.receive');

// commerce wire operations served so far (contracts/commerce/http/v1/operations.json).
foreach ([
    'reserve', 'capture', 'release', 'renew', 'status',
    'budget-preview', 'reserve-v2', 'authorize-dispatch', 'capture-v2', 'record-overdraft-v2',
    'refund-v2', 'release-v2', 'renew-v2', 'status-v2',
] as $op) {
    Route::post('/internal/v1/reservations/'.$op, CommerceWireController::class);
}
Route::post('/internal/v1/entitlements/check', CommerceWireController::class);
Route::post('/internal/v1/credit-accounts/resolve', CommerceWireController::class);
Route::post('/internal/v1/ledger/read', CommerceWireController::class);
Route::post('/internal/v1/billing-profiles/upsert', CommerceWireController::class);
Route::post('/internal/v1/billing-profiles/read', CommerceWireController::class);
Route::post('/internal/v1/entitlements/check-many', CommerceWireController::class);
Route::post('/internal/v1/overage-consents/manage', CommerceWireController::class);
Route::post('/internal/v1/documents/list', CommerceWireController::class);
Route::post('/internal/v1/payments/reconcile', CommerceWireController::class);
Route::post('/internal/v1/credit-policies/manage', CommerceWireController::class);
Route::post('/internal/v1/tariffs/manage', CommerceWireController::class);
foreach (['assign', 'sublimit', 'transfer'] as $verb) {
    Route::post('/internal/v1/quota-delegations/'.$verb, CommerceWireController::class);
}
