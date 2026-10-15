<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SchoolOrg\Presentation\Internal\SchoolWireController;

// C1.1/C1.2: the school wire operations served so far (contracts/school/http/v1/operations.json); one POST
// path each. Operations not listed here are not served yet and answer 404 like any unknown route.
foreach ([
    '/internal/v1/school-reader/get',
    '/internal/v1/crisis-stakeholder-reader/recipient-user-ids',
    '/internal/v1/school-membership-reader/school-ids',
    '/internal/v1/school-permission-reader/role-for',
    '/internal/v1/school-permission-reader/actor-ids-for',
    '/internal/v1/school-membership-reader/in-school',
    '/internal/v1/school-membership-reader/active-staff-user-ids',
    '/internal/v1/school-membership-reader/admin-director-staff-user-ids',
    '/internal/v1/platform-ban-staff-membership/deactivate-all-for-user',
    '/internal/v1/platform-ban-staff-membership/deactivate-for-school',
    '/internal/v1/platform-ban-staff-membership/restore-all-for-user',
    '/internal/v1/platform-ban-staff-membership/restore-for-school',
    '/internal/v1/school-audience/is-student-enrolled',
    '/internal/v1/school-audience/class-student-ids',
    '/internal/v1/school-audience/class-teacher-user-ids',
    '/internal/v1/school-audience/school-student-ids',
    '/internal/v1/school-audience/school-staff-user-ids',
    '/internal/v1/school-audience/class-archive-facts',
    '/internal/v1/parent-visibility/marks',
    '/internal/v1/parent-visibility/behavior',
    '/internal/v1/government-school-facts/daily-facts',
    '/internal/v1/government-school-facts/academic-year-on',
    '/internal/v1/government-school-facts/contingent-counts',
    '/internal/v1/government-school-facts/report-counts',
    '/internal/v1/student-lesson-reader/for-interval',
    '/internal/v1/visibility/check',
    '/internal/v1/school-attestation-counts-reader/counts',
    '/internal/v1/intervals/check',
    '/internal/v1/participants/read',
    '/internal/v1/schedule-source/active-school-ids',
    '/internal/v1/schedule-source/audiences',
    '/internal/v1/schedule-source/calendar',
    '/internal/v1/schedule-source/assert-rooms',
    '/internal/v1/schedule-source/term-starts-on',
] as $path) {
    Route::post($path, SchoolWireController::class);
}
