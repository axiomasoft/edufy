<?php

declare(strict_types=1);

namespace Government\Domain\Reporting\Jobs;

use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Government\Domain\Models\GovProjectionGeneration;
use Illuminate\Support\Facades\DB;

/** Trusted owner-local admission. The caller supplies the accepted filing date; no official schedule is inferred. */
final readonly class DispatchAnnualContingentSnapshot
{
    public function dispatch(string $requestKey, string $snapshotDate): GovProjectionGeneration
    {
        ServiceCatalog::requireCapability('government.school.contingent_projection');
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Annual dispatch must commit outside a SQL transaction.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $snapshotDate);
        if ($date === false || $date->format('Y-m-d') !== $snapshotDate) {
            throw new \InvalidArgumentException('Annual snapshot date must be YYYY-MM-DD.');
        }
        if (trim($requestKey) === '' || strlen($requestKey) > 200) {
            throw new \InvalidArgumentException('Annual request key must contain 1 to 200 bytes.');
        }

        return app(TenantContext::class)->runFor(TenantKey::platform(), fn (): GovProjectionGeneration => DB::transaction(function () use ($requestKey, $snapshotDate): GovProjectionGeneration {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['government:annual_contingent:claim']);
            $existing = GovProjectionGeneration::query()->where('annual_request_key', $requestKey)->first();
            if ($existing !== null) {
                if ($existing->kind !== BuildAnnualContingentSnapshotJob::KIND
                    || $existing->window_from->toDateString() !== $snapshotDate || $existing->window_to->toDateString() !== $snapshotDate) {
                    throw new \InvalidArgumentException('Annual request key already belongs to a different intent.');
                }

                return $existing;
            }

            return GovProjectionGeneration::query()->create([
                'kind' => BuildAnnualContingentSnapshotJob::KIND, 'status' => 'pending', 'annual_request_key' => $requestKey,
                'window_from' => $snapshotDate, 'window_to' => $snapshotDate, 'high_water_mark' => now('UTC'), 'attempts' => 0,
            ]);
        }));
    }
}
