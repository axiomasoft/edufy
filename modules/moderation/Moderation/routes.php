<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Moderation\Presentation\Internal\ModerationWireController;

// every moderation wire operation (contracts/moderation/http/v1/operations.json) is one POST path.
foreach ([
    '/internal/v1/case-status/read',
    '/internal/v1/sanctions/check',
    '/internal/v1/active-complaint-reader/is-active',
    '/internal/v1/held-message-reports/open',
    '/internal/v1/held-prescreen-queue/enqueue',
    '/internal/v1/listing-report-status/has-confirmed-violation',
    '/internal/v1/listing-report-status/has-open-report',
    '/internal/v1/prescreen/request',
    '/internal/v1/prescreen/status',
    '/internal/v1/prescreen-gate/resolve-held',
    '/internal/v1/queue/list',
    '/internal/v1/queue/resolve',
    '/internal/v1/reports/submit',
    '/internal/v1/school-moderation-analytics-reader/open-report-count',
    '/internal/v1/teaching-sanction-lookup/has-blocking-sanction',
    '/internal/v1/verdicts/revoke',
] as $path) {
    Route::post($path, ModerationWireController::class);
}
