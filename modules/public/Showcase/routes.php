<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Showcase\Presentation\Http\Controllers\PublicSiteController;
use Showcase\Presentation\Http\Middleware\RequirePrivateSiteLookup;

Route::get('/showcase/{slug}', [PublicSiteController::class, 'show'])
    ->middleware(RequirePrivateSiteLookup::class)
    ->name('showcase.public.site');
