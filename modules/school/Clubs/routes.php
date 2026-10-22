<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SchoolOrg\Presentation\Internal\SchoolWireController;

// Club operations served on the school wire boundary (contracts/school/http/v1/operations.json); one POST path each.
foreach ([
    '/internal/v1/club-leadership/can-lead',
    '/internal/v1/club-membership-reader/is-active-member',
    '/internal/v1/club-membership-reader/belongs-to-school',
] as $path) {
    Route::post($path, SchoolWireController::class);
}
