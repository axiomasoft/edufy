<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\Government;

/** Local consumer copy of Government/Contracts/TerritorySelection (owner: government); disposition pending:C2.1 (A2.5). */
final readonly class TerritorySelection
{
    public function __construct(
        public string $countryId,
        public string $regionId,
        public string $countryCode,
        public string $regionCode,
    ) {}
}
