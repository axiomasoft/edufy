<?php

declare(strict_types=1);

use Clubs\Presentation\Internal\AcademyWireController;
use Illuminate\Support\Facades\Route;

// C3.1: academy wire operations served so far (contracts/academy/http/v1/operations.json); one POST path each.
foreach ([
    '/internal/v1/club-leadership/can-lead',
    '/internal/v1/club-membership-reader/is-active-member',
    '/internal/v1/club-membership-reader/belongs-to-school',
] as $path) {
    Route::post($path, AcademyWireController::class);
}
