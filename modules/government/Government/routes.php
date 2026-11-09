<?php

declare(strict_types=1);

use Government\Presentation\Internal\GovernmentWireController;
use Government\Presentation\Internal\ReviewerAdmissionController;
use Illuminate\Support\Facades\Route;

Route::post('/internal/v1/vetting/approve', ReviewerAdmissionController::class);
Route::post('/internal/v1/vetting/approval-status', ReviewerAdmissionController::class);

// Government wire operations served so far (contracts/government/http/v1/operations.json); one POST path each.
foreach ([
    '/internal/v1/tenants/read', '/internal/v1/territories/read', '/internal/v1/jurisdictions/read', '/internal/v1/visibility/check'] as $path) {
    Route::post($path, GovernmentWireController::class);
}
