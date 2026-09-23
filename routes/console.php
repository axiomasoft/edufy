<?php

use Analytics\Application\Daily\SchoolAnalyticsJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Journal\Application\Jobs\MarkOverdueSubmissionsJob;
use Platform\Contracts\TenantContext;
use SchoolOrg\Contracts\ScheduleSource;
use Timetable\Application\Jobs\MaterializeScheduleJob;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('relay:sweep')->everyMinute();

Artisan::command('timetable:materialize', function (): void {
    $tenant = app(TenantContext::class);
    $source = app(ScheduleSource::class);
    $tenant->runPlatform(function () use ($source): void {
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

Artisan::command('journal:mark-overdue', function (): void {
    $tenant = app(TenantContext::class);
    $source = app(ScheduleSource::class);
    $tenant->runPlatform(function () use ($source): void {
        $afterId = null;
        do {
            $ids = $source->activeSchoolIds(afterId: $afterId, limit: 100);
            foreach ($ids as $schoolId) {
                MarkOverdueSubmissionsJob::dispatch(schoolId: $schoolId);
            }
            $afterId = $ids === [] ? null : $ids[array_key_last($ids)];
        } while (count($ids) === 100);
    });
})->purpose('Перевести просроченные назначенные сдачи в late');

Schedule::command('journal:mark-overdue')->everyMinute()->withoutOverlapping();

Artisan::command('contingent:expire-prescreen-holds-all', function (): void {
    $tenant = app(TenantContext::class);
    $source = app(ScheduleSource::class);

    $tenant->runPlatform(function () use ($source): void {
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

Artisan::command('analytics:school-daily', function (): void {
    $runAt = Carbon::now('UTC')->toDateTimeImmutable();
    app(TenantContext::class)->runPlatform(
        operation: fn (): int => app(SchoolAnalyticsJob::class)->run(runAt: $runAt),
    );
})->purpose('Инкрементальный пересчёт школьной аналитики за D−1');

Schedule::command('analytics:school-daily')
    ->dailyAt('02:00')
    ->timezone('UTC')
    ->withoutOverlapping();
