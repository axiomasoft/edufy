<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Platform\Presentation\Internal\PlatformWireController;

foreach ([
    '/internal/v1/tenants/read',
    '/internal/v1/transcript-cleanup/authorize',
    '/internal/v1/subject-erasure/authorize',
    '/internal/v1/erasure-review-source/requests',
    '/internal/v1/settings/snapshot',
    '/internal/v1/settings/snapshot-v2',
    '/internal/v1/settings-catalog-sync/synchronize',
    '/internal/v1/scope-level-registry/active-levels-for',
    '/internal/v1/audit-read-feed/for-action',
    '/internal/v1/settings-port/explain',
    '/internal/v1/settings-port/forget',
    '/internal/v1/settings-port/put',
    '/internal/v1/settings-port/resolve',
    '/internal/v1/settings-port/resolve-many',
    '/internal/v1/lifecycle/submit',
    '/internal/v1/lifecycle/status',
    '/internal/v1/lifecycle/ack',
    '/internal/v1/policy-intents/acquire',
    '/internal/v1/policy-intents/read',
    '/internal/v1/lifecycle-school-directory/read',
    '/internal/v1/lifecycle-school-directory/school-ids',
] as $path) {
    Route::post($path, PlatformWireController::class);
}
