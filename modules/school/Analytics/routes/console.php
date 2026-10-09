<?php

declare(strict_types=1);

use Analytics\Application\Daily\SchoolAnalyticsJob;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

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
