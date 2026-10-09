<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Application\Ports\Government\TerritoryReader;
use SchoolOrg\Application\Ports\Government\TerritorySelection;

/** A2.5: government capability is not available in the school service until pending:C2.1; every call throws before any SQL/IO. */
final class GovernmentTerritoryReader implements TerritoryReader
{
    public function activePair(string $countryCode, string $regionCode): ?TerritorySelection
    {
        throw new CapabilityUnavailable('school.government.territory_reader.activePair', 'government', 'pending:C2.1');
    }
}
