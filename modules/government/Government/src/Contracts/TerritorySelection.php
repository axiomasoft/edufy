<?php

declare(strict_types=1);

namespace Government\Contracts;

final readonly class TerritorySelection
{
    public function __construct(
        public string $countryId,
        public string $regionId,
        public string $countryCode,
        public string $regionCode,
    ) {}
}
