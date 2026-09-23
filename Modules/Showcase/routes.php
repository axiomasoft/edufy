<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Showcase\Http\Controllers\PublicSiteController;

Route::get('/showcase/{slug}', [PublicSiteController::class, 'show'])->name('showcase.public.site');
