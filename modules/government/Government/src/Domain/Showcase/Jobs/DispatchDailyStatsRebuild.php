<?php

declare(strict_types=1);

namespace Government\Domain\Showcase\Jobs;

use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Showcase\IncrementalWindow;
use Government\Infrastructure\Composition\GovernmentAdmission;
use Illuminate\Support\Facades\DB;

/** Owner-local admission only: no directory, facts, queue transport or report principal. */
final readonly class DispatchDailyStatsRebuild
{
    public function dispatch(string $requestKey, DateTimeImmutable $runAt, ?IncrementalWindow $window = null): GovProjectionGeneration
    {
        GovernmentAdmission::require('government.school.daily_projection');
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Daily dispatch must commit outside a SQL transaction.');
        }
        if (trim($requestKey) === '' || strlen($requestKey) > 200) {
            throw new \InvalidArgumentException('Daily request key must contain 1 to 200 bytes.');
        }
        $window ??= IncrementalWindow::nightly($runAt);
        $from = $window->targetDate->format('Y-m-d');
        $to = ($window->rangeEnd ?? $window->targetDate)->format('Y-m-d');
        if ($to >= $runAt->format('Y-m-d')) {
            throw new \InvalidArgumentException('Backfill cannot rewrite today or future dates.');
        }

        return app(TenantContext::class)->runFor(TenantKey::platform(), fn (): GovProjectionGeneration => DB::transaction(function () use ($requestKey, $runAt, $from, $to): GovProjectionGeneration {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['government:daily_stats:claim']);
            $existing = GovProjectionGeneration::query()->where('request_key', $requestKey)->first();
            if ($existing !== null) {
                if ($existing->window_from->toDateString() !== $from || $existing->window_to->toDateString() !== $to) {
                    throw new \InvalidArgumentException('Daily request key already belongs to a different window.');
                }

                return $existing;
            }

            return GovProjectionGeneration::query()->create([
                'kind' => RebuildMinistryStatsDailyJob::KIND, 'status' => 'pending', 'request_key' => $requestKey,
                'window_from' => $from, 'window_to' => $to, 'high_water_mark' => $runAt->format(DATE_ATOM), 'attempts' => 0,
            ]);
        }));
    }
}
