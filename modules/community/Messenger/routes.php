<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Messenger\Presentation\Internal\MessengerWireController;

Route::post('/internal/v1/visibility/check', MessengerWireController::class);
