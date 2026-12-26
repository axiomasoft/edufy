<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use Billing\Infrastructure\Tariffler\Quotas\SchoolInternalSublimitService;
use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Database\PostgresConnection;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\PolicyView;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Funding\MinorUnits;

final readonly class BatchEntitlementHandlers
{
    public function __construct(
        private EdufyAuthorityVerifier $authority,
        private CatalogStore $catalog,
        private DecideAccess $access,
        private ConfigureFunding $funding,
        private GrantLedger $grants,
    ) {}

    public function check(OperationRequest $request): HandlerResult
    {
        $payload = $request->payload;
        if ($request->caller->service === 'public') {
            return $this->checkSchoolFeature($request, 'public', 'platform.school_portal');
        }
        if ($request->caller->service === 'school' && $request->actorCredential === null) {
            return $this->checkSchoolFeature($request, 'school', 'platform.school_crm');
        }
        if (str_starts_with($payload['actor_ref'], 'service:')) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $actor = TariffManageHandlers::ref($payload['actor_ref']);
        $beneficiary = TariffManageHandlers::ref($payload['beneficiary_ref']);
        $scope = $request->scope;
        $schoolId = $payload['school_id'] ?? ($beneficiary->type === 'school' ? $beneficiary->externalId : null);
        if ($scope['owner'] !== 'commerce'
            || ($scope['type'] === 'school' && $scope['id'] !== $schoolId)
            || ($schoolId !== null && $scope['type'] !== 'school')
            || ($beneficiary->type === 'school' && $schoolId !== $beneficiary->externalId)
            || ($schoolId === null && ! in_array($scope['type'], ['person', 'platform'], true))
            || ($scope['type'] === 'person' && $scope['id'] !== $actor->externalId)
            || ($scope['type'] === 'platform' && $scope['id'] !== null)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($request->caller->service === 'files') {
            if ($beneficiary->type !== 'school' || $payload['service_contexts'] !== ['school_lesson'] || $payload['include_wallets']
                || ! array_all($payload['feature_keys'], static fn (string $key): bool => str_starts_with($key, 'vaulter.'))) {
                throw new WireException(ErrorCode::Forbidden);
            }
        } elseif ($this->authority->actor($request) !== $actor->externalId) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $space = new Ref('edufy', 'space', config('tariffler.space_id'));
        $school = $schoolId === null ? null : new Ref('edufy', 'school', $schoolId);

        return $this->evaluate($space, $actor, $beneficiary, $school, $payload);
    }

    private function evaluate(Ref $space, Ref $actor, Ref $beneficiary, ?Ref $school, array $payload): HandlerResult
    {
        // Obtain owner evidence at Tx0, then evaluate every feature and wallet on one snapshot.
        $keys = $payload['include_wallets'] ? array_unique([...$payload['feature_keys'], 'ai.credits']) : $payload['feature_keys'];
        $proofs = [];
        foreach ($payload['service_contexts'] as $context) {
            $proofs[$context] = $this->authority->verify(
                new AccessQuery($space, $actor, $beneficiary, $keys[0], $context, seller: $school),
                DecideAccess::ACTION,
            );
        }

        return PolicyView::snapshot($this->catalog, function (PostgresConnection $db) use ($space, $actor, $beneficiary, $keys, $payload, $proofs): HandlerResult {
            $at = CommandJournal::now($db);
            $features = $wallets = [];
            foreach ($proofs as $context => $proof) {
                foreach ($keys as $key) {
                    $query = new AccessQuery($space, $actor, $beneficiary, $key, $context, effectiveAt: $at);
                    $decision = $this->access->onSnapshot($db, $query, $proof, DecideAccess::ACTION, required: true);
                    if ($payload['include_wallets'] && $key === 'ai.credits') {
                        $wallets[$context] = $this->wallet($db, $query, $decision, $at);
                    }
                    if (in_array($key, $payload['feature_keys'], true) && ! isset($features[$key])) {
                        $features[$key] = self::feature($db, $space->externalId, $decision);
                    }
                }
            }

            return self::result($at, $features, $wallets);
        });
    }

    private function checkSchoolFeature(OperationRequest $request, string $caller, string $feature): HandlerResult
    {
        $scope = $request->scope;
        $payload = $request->payload;
        $schoolId = $scope['id'];
        if ($scope['owner'] !== 'commerce' || $scope['purpose'] !== 'entitlements.check_many' || $scope['type'] !== 'school'
            || $schoolId === null || $request->actorCredential !== null || $payload['actor_ref'] !== 'service:'.$caller
            || $payload['beneficiary_ref'] !== 'school:'.$schoolId || ($payload['school_id'] ?? $schoolId) !== $schoolId
            || $payload['service_contexts'] !== ['school_lesson'] || $payload['feature_keys'] !== [$feature]
            || $payload['include_wallets']) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $school = new Ref('edufy', 'school', $schoolId);

        return $this->evaluate(new Ref('edufy', 'space', config('tariffler.space_id')),
            new Ref('edufy', 'service', $caller), $school, $school, $payload);
    }

    private static function feature(PostgresConnection $db, string $space, CoverageDecision $decision): array
    {
        return [
            'outcome' => $decision->outcome === DecisionOutcome::Allow ? 'allow' : 'deny',
            'reason' => $decision->reason->value,
            'evaluated_attributes' => (object) $decision->attributes,
            'meter_policy_ref' => $decision->termId === null ? null : $db->table('trf_plan_terms')
                ->where(['space_id' => $space, 'id' => $decision->termId])->value('meter_policy_ref'),
        ];
    }

    private static function result(DateTimeImmutable $at, array $features, array $wallets): HandlerResult
    {
        return new HandlerResult(['result' => [
            'evaluated_at' => $at->format(DATE_ATOM), 'features' => (object) $features, 'wallets' => (object) $wallets,
        ]]);
    }

    private function wallet(PostgresConnection $db, AccessQuery $query, CoverageDecision $decision, DateTimeImmutable $at): array
    {
        $space = $query->space->externalId;
        $included = $topup = $reserved = '0';
        $mode = $decision->attributes['overage_ux_mode'] ?? 'hard_stop';
        $meter = $db->table('trf_meters')->where(['space_id' => $space, 'meter_key' => 'ai.credits', 'version' => '1'])->value('id');
        $binding = $meter === null ? null : $this->funding->bindingAt($db, $space, $decision, $meter, $at)['binding'];
        if ($binding !== null) {
            $includedPool = $this->funding->bindingPools($db, $space, $binding);
            foreach ($includedPool as $rank => $pool) {
                $remaining = MinorUnits::max('0', $this->grants->eligibleOn($db, $space, $pool, $at));
                if ($rank === 0) {
                    $included = $remaining;
                } else {
                    $topup = bcadd($topup, $remaining, 0);
                }
            }
            $sublimit = app(SchoolInternalSublimitService::class)->remainingAt($db, $query, $decision, $meter, $at, $binding);
            $limit = $decision->limitMinor;
            if ($sublimit !== null) {
                $limit = $limit === null ? $sublimit : MinorUnits::min($limit, $sublimit);
            }
            if ($limit !== null) {
                $included = MinorUnits::min($included, $limit);
                $topup = MinorUnits::min($topup, bcsub($limit, $included, 0));
            }

            $reserved = (string) $db->table('trf_reservation_parts as p')
                ->join('trf_reservations as r', static fn ($join) => $join->on('r.space_id', '=', 'p.space_id')
                    ->on('r.id', '=', 'p.reservation_id'))
                ->join('trf_decision_snapshots as s', static fn ($join) => $join->on('s.space_id', '=', 'r.space_id')
                    ->on('s.id', '=', 'r.snapshot_id'))
                ->where(['p.space_id' => $space, 'p.meter_id' => $meter])
                ->whereIn('r.state', ['held', 'dispatching', 'pending_reconciliation'])
                ->whereRaw("s.body #>> '{query,context}' = ?", [$query->serviceContext])
                ->whereRaw("s.body #> '{query,beneficiary}' = ?::jsonb", [$query->beneficiary->key()])
                ->selectRaw('coalesce(sum(p.included_max + p.billable_max), 0) as balance')->value('balance');
        }

        return [
            'unit' => 'credit', 'scale' => 4, 'available_credits_minor' => bcadd($included, $topup, 0),
            'reserved_credits_minor' => $reserved, 'included_remaining_minor' => $included,
            'topup_remaining_minor' => $topup, 'overage_ux_mode' => $mode,
        ];
    }
}
