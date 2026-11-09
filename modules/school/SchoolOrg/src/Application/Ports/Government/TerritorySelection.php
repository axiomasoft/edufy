<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\Government;

/** Local consumer copy of Government/Contracts/TerritorySelection (owner: government); owning Government territory protocol pending. */
final readonly class TerritorySelection
{
    public function __construct(
        public string $countryId,
        public string $regionId,
        public string $countryCode,
        public string $regionCode,
    ) {}
}
