<?php

namespace App\Providers;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // API-контракт плоский: ответы вида {id, ws_url, ...} без обёртки data.
        // Клиенты читают поля с верхнего уровня, поэтому глобально снимаем wrapping JsonResource.
        JsonResource::withoutWrapping();
    }
}
