<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SchoolOrg\Presentation\Internal\SchoolWireController;

Route::post('/internal/v1/facts/read', SchoolWireController::class);
