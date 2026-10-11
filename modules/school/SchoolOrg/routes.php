<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SchoolOrg\Presentation\Internal\SchoolWireController;

// C1.1: the school wire operations served in this iteration (contracts/school/http/v1/operations.json); one POST
// path each. Operations not listed here are not served yet and answer 404 like any unknown route.
foreach ([
    '/internal/v1/school-reader/get',
    '/internal/v1/platform-ban-staff-membership/deactivate-all-for-user',
    '/internal/v1/platform-ban-staff-membership/deactivate-for-school',
    '/internal/v1/platform-ban-staff-membership/restore-all-for-user',
    '/internal/v1/platform-ban-staff-membership/restore-for-school',
] as $path) {
    Route::post($path, SchoolWireController::class);
}
