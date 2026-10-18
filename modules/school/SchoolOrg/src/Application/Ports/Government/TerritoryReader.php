<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\Government;

/** Local consumer copy of Government/Contracts/TerritoryReader (owner: government); owning Government territory protocol pending. */
interface TerritoryReader
{
    public function activePair(string $countryCode, string $regionCode): ?TerritorySelection;
}
