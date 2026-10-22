<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Social\Presentation\Internal\CommunityWireController;

// WireKernel dispatches only declared owner operations with registered handlers.
Route::post('/internal/v1/{resource}/{verb}', CommunityWireController::class)
    ->where(['resource' => '[a-z][a-z0-9-]*', 'verb' => '[a-z][a-z0-9-]*']);
