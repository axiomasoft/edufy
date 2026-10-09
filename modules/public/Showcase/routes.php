<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Showcase\Http\Controllers\PublicSiteController;
use Showcase\Http\Middleware\RequirePrivateSiteLookup;

Route::get('/showcase/{slug}', [PublicSiteController::class, 'show'])
    ->middleware(RequirePrivateSiteLookup::class)
    ->name('showcase.public.site');
