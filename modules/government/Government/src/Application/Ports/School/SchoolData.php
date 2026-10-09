<?php

declare(strict_types=1);

namespace Government\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/SchoolData (owner: school); disposition pending:C1.1 (A2.5). */
final readonly class SchoolData
{
    public function __construct(
        public string $id,
        public string $timezone,
        public bool $isActive,
        public ?string $countryId = null,
        public ?string $regionId = null,
    ) {}
}
