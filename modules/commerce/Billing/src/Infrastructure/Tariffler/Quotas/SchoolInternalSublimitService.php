<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Quotas;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Sponsorship\Coverage\CoverageEdge;
use Tariffler\Sponsorship\Coverage\CoveragePeriod;
use Tariffler\Sponsorship\Coverage\SetCoverage;

final readonly class SchoolInternalSublimitService
{
    public function __construct(private ConfigureFunding $funding, private SetCoverage $coverage) {}

    public function remainingAt(PostgresConnection $db, AccessQuery $query, CoverageDecision $decision,
        string $meter, DateTimeImmutable $at, \stdClass $binding): ?string
    {
        $space = $query->space->externalId;
        $remaining = $this->funding->readSublimitsAt(
            $db, $space, $decision, $meter, $at, $query->coveragePath, $binding,
        )['min_remaining'];
        if (! str_starts_with($binding->coverage_selector, 'edge:')) {
            return $remaining;
        }

        $delegated = $db->scalar(<<<'SQL'
            SELECT min(greatest(0, c.amount - coalesce(w.held, 0) - coalesce(w.used, 0)))::text
            FROM commerce.trf_delegated_caps(?, ?, coalesce(?::bigint,
                (SELECT policy_epoch FROM commerce.trf_spaces WHERE id=?)), ?) c
            LEFT JOIN commerce.trf_binding_windows w ON w.space_id=? AND w.pool_id=c.pool_id
                AND w.sublimit_key=c.key AND w.period_key=c.period_key
            SQL, [$space, $binding->id, $decision->policyEpoch, $space, CatalogStore::timestamp($at), $space]);

        return $delegated === null ? $remaining : ($remaining === null ? $delegated : MinorUnits::min($remaining, $delegated));
    }

    public function delegate(string $selector, CoverageEdge $edge, DateTimeImmutable $from, int $revision, callable $proof): void
    {
        $valid = new CoveragePeriod($from);
        $admin = $proof(SetCoverage::ACTION, $selector, $revision, SetCoverage::input($edge, $valid));
        $result = $this->coverage->setCoverage($selector, $revision, $edge, $valid, $admin);
        if ($result->rejection !== null) {
            throw new WireException(ErrorCode::Conflict);
        }
    }

    public function bind(string $assignment, Ref $basis, Ref $scope, string $selector, object $pool, DateTimeImmutable $from,
        ?string $limit, ?FundingCalendar $calendar, array $secondary, int $revision, callable $proof): string
    {
        $key = 'quota:'.hash('sha256', $assignment.'/'.$pool->meter_id.'/'.$selector.'/'.$scope->key());
        // A daily policy is separate from the selected pool binding. Tariffler would
        // otherwise also charge a monthly window against the same daily allowance.
        if ($calendar === null) {
            $daily = 'daily:'.$key;
            $expected = (int) DB::table('trf_pool_bindings')->where([
                'space_id' => config('tariffler.space_id'), 'binding_key' => $daily,
            ])->max('revision');
            $args = [$assignment, $basis, 'daily:'.$selector, $scope, $pool->meter_id, $pool->pool_uuid, $from, null,
                $daily, $limit, new FundingCalendar(new Ref('edufy', 'calendar', 'daily'), '1', 'Europe/Moscow')];
            $this->writeBinding($daily, $expected, $args, $proof);
            $limit = null;
        }

        return $this->writeBinding($key, $revision, [$assignment, $basis, $selector, $scope, $pool->meter_id,
            $pool->pool_uuid, $from, null, $limit === null ? null : $key, $limit, $limit === null ? null : $calendar,
            $secondary], $proof);
    }

    private function writeBinding(string $key, int $revision, array $args, callable $proof): string
    {
        $admin = $proof(ConfigureFunding::BIND_POOL, $key, $revision, ConfigureFunding::bindingInput(...$args));

        return $this->funding->bindPool($admin, $revision, ...$args)->resultRef ?? throw new WireException(ErrorCode::Conflict);
    }
}
