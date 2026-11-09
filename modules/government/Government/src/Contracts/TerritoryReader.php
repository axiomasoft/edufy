<?php

declare(strict_types=1);

namespace Government\Contracts;

interface TerritoryReader
{
    public function activePair(string $countryCode, string $regionCode): ?TerritorySelection;
}
