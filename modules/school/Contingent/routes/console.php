<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use SchoolOrg\Contracts\ScheduleSource;

Artisan::command('contingent:expire-prescreen-holds-all', function (): void {
    $tenant = app(TenantContext::class);
    $source = app(ScheduleSource::class);

    $tenant->runFor(TenantKey::platform(), function () use ($source): void {
        $afterId = null;
        do {
            $ids = $source->activeSchoolIds(afterId: $afterId, limit: 100);
            foreach ($ids as $schoolId) {
                retry(3, fn (): int => Artisan::call('contingent:expire-prescreen-holds', ['schoolId' => $schoolId]));
            }
            $afterId = $ids === [] ? null : $ids[array_key_last($ids)];
        } while (count($ids) === 100);
    });
})->purpose('Запустить expiry hold пре-скрина отдельно в контексте каждой активной школы');

Schedule::command('contingent:expire-prescreen-holds-all')->everyMinute()->withoutOverlapping();
