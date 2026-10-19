<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use SchoolOrg\Contracts\ScheduleSource;
use Timetable\Application\Jobs\MaterializeScheduleJob;

Artisan::command('timetable:materialize', function (): void {
    $tenant = app(TenantContext::class);
    $source = app(ScheduleSource::class);
    $tenant->runFor(TenantKey::platform(), function () use ($source): void {
        $afterId = null;
        do {
            $ids = $source->activeSchoolIds(afterId: $afterId, limit: 100);
            foreach ($ids as $schoolId) {
                MaterializeScheduleJob::dispatch(schoolId: $schoolId);
            }
            $afterId = $ids === [] ? null : $ids[array_key_last($ids)];
        } while (count($ids) === 100);
    });
})->purpose('Материализовать расписание активных школ в сессии журнала');

Schedule::command('timetable:materialize')->dailyAt('02:00')->withoutOverlapping();
