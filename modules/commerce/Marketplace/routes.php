<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Marketplace\Presentation\Internal\StorefrontHandlers;

foreach (['storefront/catalog', 'storefront/cart', 'storefront/checkout', 'storefront/orders',
    'b2b-quotes/request', 'b2b-quotes/approve', 'b2b-quotes/convert'] as $path) {
    Route::post('/internal/v1/'.$path, StorefrontHandlers::class);
}
