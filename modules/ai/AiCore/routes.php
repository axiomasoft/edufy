<?php

declare(strict_types=1);

use AiCore\Presentation\Internal\StudentWorkspaceHandlers;
use Illuminate\Support\Facades\Route;

foreach (array_keys(StudentWorkspaceHandlers::OPERATIONS) as $path) {
    Route::post('/internal/v1/'.$path, StudentWorkspaceHandlers::class);
}
