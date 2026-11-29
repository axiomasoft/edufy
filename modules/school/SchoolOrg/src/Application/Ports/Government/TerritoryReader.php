<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\Government;

/** School reads the active country and region through government.territories.read. */
interface TerritoryReader
{
    public function activePair(string $countryCode, string $regionCode): ?TerritorySelection;
}
