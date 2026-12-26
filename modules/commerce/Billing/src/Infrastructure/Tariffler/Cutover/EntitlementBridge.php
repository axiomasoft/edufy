<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Cutover;

use Billing\Infrastructure\Tariffler\TarifflerPoolRefRepository;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tariffler\Core\Data\Ref;

final readonly class EntitlementBridge
{
    public function __construct(private TarifflerPoolRefRepository $pools) {}

    public function funding(Ref $holder): array
    {
        $space = config('tariffler.space_id');
        $primary = $this->pools->get($space, $holder);
        $pools = DB::connection('commerce')->table('bil_tariffler_pool_refs as r')
            ->join('trf_meters as m', fn ($j) => $j->on('m.space_id', '=', 'r.space_id')->whereRaw('m.id::text = r.meter_id'))
            ->where(['r.space_id' => $space, 'r.owner_type' => $holder->type, 'r.owner_id' => $holder->externalId,
                'm.meter_key' => 'ai.credits', 'm.unit' => 'credit', 'm.scale' => 4])->orderBy('r.pool_uuid')->pluck('r.pool_uuid')->all();
        if (! in_array($primary->pool_uuid, $pools, true)) {
            throw new DomainException('invalid_credit_pool');
        }

        return [$primary->pool_uuid, $pools];
    }
}
