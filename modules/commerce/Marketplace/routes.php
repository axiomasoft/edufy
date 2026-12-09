<?php

declare(strict_types=1);

use Marketplace\Presentation\Internal\StorefrontHandlers;
use Illuminate\Support\Facades\Route;

foreach (['storefront/catalog', 'storefront/cart', 'storefront/checkout', 'storefront/orders',
    'b2b-quotes/request', 'b2b-quotes/approve', 'b2b-quotes/convert'] as $path) {
    Route::post('/internal/v1/'.$path, StorefrontHandlers::class);
}
