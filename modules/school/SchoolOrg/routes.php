<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SchoolOrg\Presentation\Internal\AssistedProcessHandlers;
use SchoolOrg\Presentation\Internal\SchoolWireController;

// The school wire operations served so far (contracts/school/http/v1/operations.json); one POST
// path each. Operations not listed here are not served yet and answer 404 like any unknown route.
foreach ([
    '/internal/v1/tenants/read',
    '/internal/v1/tenants/census',
    '/internal/v1/platform-ban-staff-membership/deactivate-all-for-user',
    '/internal/v1/platform-ban-staff-membership/deactivate-for-school',
    '/internal/v1/platform-ban-staff-membership/restore-all-for-user',
    '/internal/v1/platform-ban-staff-membership/restore-for-school',
    '/internal/v1/parent-visibility/check',
    '/internal/v1/enrollment/activate',
    '/internal/v1/government-school-facts/daily-facts',
    '/internal/v1/government-school-facts/academic-year-on',
    '/internal/v1/government-school-facts/contingent-counts',
    '/internal/v1/government-school-facts/report-counts',
    '/internal/v1/visibility/check',
    '/internal/v1/school-attestation-counts-reader/counts',
    '/internal/v1/actor-context/resolve',
    '/internal/v1/audience/resolve',
    '/internal/v1/enrollment/verify',
    '/internal/v1/structure/read',
    '/internal/v1/billing-profile/read',
] as $path) {
    Route::post($path, SchoolWireController::class);
}

foreach (array_keys(AssistedProcessHandlers::OPERATIONS) as $path) {
    Route::post('/internal/v1/assisted-processes/'.$path, AssistedProcessHandlers::class);
}
