<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\Government;

/** Local consumer copy of Government/Contracts/TerritoryReader (owner: government); disposition pending:C2.1 (A2.5). */
interface TerritoryReader
{
    public function activePair(string $countryCode, string $regionCode): ?TerritorySelection;
}
