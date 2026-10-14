<?php

declare(strict_types=1);

use Government\Presentation\Internal\GovernmentWireController;
use Illuminate\Support\Facades\Route;

// C2.1/C2.2: government wire operations served so far (contracts/government/http/v1/operations.json); one POST path each.
foreach (['/internal/v1/territories/read', '/internal/v1/jurisdictions/read', '/internal/v1/visibility/check'] as $path) {
    Route::post($path, GovernmentWireController::class);
}
