<?php

namespace App\Providers;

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
        // API-конверт — дефолтный для Laravel: одиночные ресурсы и коллекции оборачиваются
        // в {data: ...}, пагинация добавляет {data, meta} (см. API_Endpoints §1). Обёртку
        // НЕ снимаем (JsonResource::withoutWrapping() не вызываем) — это единый контракт для
        // всех срезов: согласия, старт сессии, задачи сессии читаются под ключом data.
    }
}
