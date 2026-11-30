<?php

declare(strict_types=1);

namespace Billing\Application\Cutover;

use Billing\Contracts\SchoolPortalEntitlementPort;
use Billing\Infrastructure\Tariffler\TarifflerPoolRefRepository;
use DomainException;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\PolicyView;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Storage\CatalogStore;

final readonly class EntitlementBridge implements SchoolPortalEntitlementPort
{
    public function __construct(
        private TarifflerPoolRefRepository $pools,
        private CatalogStore $catalog,
        private DecideAccess $access,
    ) {}

    public function allowsSchoolPortal(string $schoolId): bool
    {
        $query = new AccessQuery(
            new Ref('edufy', 'space', config('tariffler.space_id')),
            new Ref('edufy', 'service', 'commerce'),
            new Ref('edufy', 'school', $schoolId),
            'platform.school_portal',
            'school_lesson', // The tariff catalog assigns school plans in this context.
        );
        // Marketplace checks the active tenant. This internal read evaluates the school's tariff as Commerce.
        $proof = new AuthorityProof(DecideAccess::ACTION, $query->actor, $query->beneficiary, $query->serviceContext, null, []);

        return PolicyView::snapshot($this->catalog, fn (PostgresConnection $db): bool =>
            $this->access->onSnapshot($db, $query, $proof, DecideAccess::ACTION, required: false)->outcome === DecisionOutcome::Allow);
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
