<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Journal\Application\HomeworkDecision\ApplyHomeworkArchiveIntent;
use Journal\Application\Jobs\MarkOverdueSubmissionsJob;
use SchoolOrg\Contracts\ScheduleSource;

Artisan::command('journal:mark-overdue', function (): void {
    $tenant = app(TenantContext::class);
    $source = app(ScheduleSource::class);
    $tenant->runFor(TenantKey::platform(), function () use ($source): void {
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

Artisan::command('journal:sweep-homework-effects', function (): void {
    $tenant = app(TenantContext::class);
    $source = app(ScheduleSource::class);
    $sweeper = app(ApplyHomeworkArchiveIntent::class);

    $schoolIds = $tenant->runFor(TenantKey::platform(), function () use ($source): array {
        $all = [];
        $afterId = null;
        do {
            $ids = $source->activeSchoolIds(afterId: $afterId, limit: 100);
            array_push($all, ...$ids);
            $afterId = $ids === [] ? null : $ids[array_key_last($ids)];
        } while (count($ids) === 100);

        return $all;
    });

    foreach ($schoolIds as $schoolId) {
        $sweeper->sweepSchool(schoolId: $schoolId, limit: 50);
    }
})->purpose('Доставить отложенные archive-интенты для проверенных домашних работ');

Schedule::command('journal:sweep-homework-effects')->everyMinute()->withoutOverlapping();
