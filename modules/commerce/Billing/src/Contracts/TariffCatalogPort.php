<?php

declare(strict_types=1);

namespace Billing\Contracts;

interface TariffCatalogPort
{
    /**
     * @param  list<string>  $versionIds
     * @return array<string, array{sku: string, name: string, price_minor: ?int, currency: string, tax_class: ?string}>
     */
    public function publishedVersions(array $versionIds): array;
}
