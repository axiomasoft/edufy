<?php

declare(strict_types=1);

namespace Billing\Application\Cutover;

use Billing\Contracts\SchoolPortalEntitlementPort;
use Billing\Infrastructure\Tariffler\TarifflerPoolRefRepository;
use Closure;
use DomainException;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\DecisionOutcome;

final readonly class EntitlementBridge implements SchoolPortalEntitlementPort
{
    /** @param Closure(string): WireClient $ownerClient */
    public function __construct(
        private TarifflerPoolRefRepository $pools,
        private Closure $ownerClient,
        private DecideAccess $access,
    ) {}

    public function allowsSchoolPortal(string $schoolId): bool
    {
        $credential = request()->header('X-Actor-Credential');
        if (! is_string($credential) || $credential === '') {
            return false;
        }

        try {
            $id = CallContext::uuid();
            $principal = (new PrincipalClient(($this->ownerClient)('identity')))->validate('commerce', new CallContext(
                $id, $id, ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'],
                actorCredential: $credential,
            ));
            $actor = $principal->facts['account_id'] ?? null;
            if ($principal->denied() || ! is_string($actor) || ! Str::isUuid($actor)) {
                return false;
            }

            $decision = $this->access->decide(new AccessQuery(
                new Ref('edufy', 'space', config('tariffler.space_id')),
                new Ref('edufy', 'user', $actor),
                new Ref('edufy', 'school', $schoolId),
                'platform.school_portal',
                'school_lesson', // The tariff catalog assigns school plans in this context.
            ));
        } catch (WireException) {
            return false;
        }

        return $decision->outcome === DecisionOutcome::Allow;
    }

    public function allowsPublicSchoolPortal(string $schoolId): bool
    {
        return $this->access->decide(new AccessQuery(
            new Ref('edufy', 'space', config('tariffler.space_id')),
            new Ref('edufy', 'service', 'public'),
            new Ref('edufy', 'school', $schoolId),
            'platform.school_portal',
            'school_lesson',
        ))->outcome === DecisionOutcome::Allow;
    }

    public function funding(Ref $holder): array
    {
        $space = config('tariffler.space_id');
        $primary = $this->pools->get($space, $holder);
        $pools = DB::connection('commerce')->table('bil_tariffler_pool_refs as r')
            ->join('trf_meters as m', fn ($j) => $j->on('m.space_id', '=', 'r.space_id')->on('m.id', '=', 'r.meter_id'))
            ->where(['r.space_id' => $space, 'r.owner_type' => $holder->type, 'r.owner_id' => $holder->externalId,
                'm.meter_key' => 'ai.credits', 'm.unit' => 'credit', 'm.scale' => 4])->orderBy('r.pool_uuid')->pluck('r.pool_uuid')->all();
        if (!in_array($primary->pool_uuid, $pools, true)) {
            throw new DomainException('invalid_credit_pool');
        }
        return [$primary->pool_uuid, $pools];
    }
}
