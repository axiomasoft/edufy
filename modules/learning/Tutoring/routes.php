<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Tutoring\Presentation\Internal\LearningWireController;

// C3.2: the only served learning wire operation (contracts/learning/http/v1/operations.json).
Route::post('/internal/v1/capabilities/discover', LearningWireController::class);
