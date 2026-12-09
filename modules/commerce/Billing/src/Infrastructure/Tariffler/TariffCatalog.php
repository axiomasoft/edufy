<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use Billing\Contracts\TariffCatalogPort;
use Tariffler\Core\Storage\CatalogStore;

final readonly class TariffCatalog implements TariffCatalogPort
{
    public function __construct(private CatalogStore $catalog) {}

    public function publishedVersions(array $versionIds): array
    {
        $versions = $this->catalog->connection()->table('trf_plan_versions as v')
            ->join('trf_plans as p', static fn ($join) => $join->on('p.space_id', '=', 'v.space_id')->on('p.id', '=', 'v.plan_id'))
            ->where('v.space_id', config('tariffler.space_id'))
            ->where('v.state', 'published')
            ->whereNull('p.retired_at')
            ->whereIn('v.id', $versionIds)
            ->get(['v.id', 'v.version', 'p.plan_key', 'p.title']);

        $plans = [];
        foreach ($versions as $version) {
            $price = config('billing.tariff_prices.'.$version->id, []);
            $minor = $price['price_minor'] ?? null;
            $plans[$version->id] = [
                'sku' => $version->plan_key.'-v'.$version->version,
                'name' => $version->title,
                'price_minor' => is_int($minor) && $minor >= 0 ? $minor : null,
                'currency' => $price['currency'] ?? 'RUB',
                'tax_class' => $price['tax_class'] ?? null,
            ];
        }

        return $plans;
    }
}
