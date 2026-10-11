<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Platform\Presentation\Internal\PlatformWireController;

foreach ([
    '/internal/v1/settings/snapshot',
    '/internal/v1/settings-catalog-sync/synchronize',
    '/internal/v1/scope-level-registry/active-levels-for',
    '/internal/v1/audit-read-feed/for-action',
    '/internal/v1/settings-port/explain',
    '/internal/v1/settings-port/forget',
    '/internal/v1/settings-port/put',
    '/internal/v1/settings-port/resolve',
    '/internal/v1/settings-port/resolve-many',
] as $path) {
    Route::post($path, PlatformWireController::class);
}
