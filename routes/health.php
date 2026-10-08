<?php

declare(strict_types=1);

use App\Runtime\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('up', HealthController::class)->name('runtime.health');
