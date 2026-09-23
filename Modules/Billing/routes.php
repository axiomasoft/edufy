<?php

declare(strict_types=1);

use Billing\Presentation\Http\PaymentWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/billing/webhooks/{provider}', PaymentWebhookController::class)
    ->name('billing.webhooks.receive');
