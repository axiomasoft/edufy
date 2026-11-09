<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/SchoolReader (owner: school); delegated locally inside cell school. */
interface SchoolReader
{
    public function get(string $schoolId): ?SchoolData;
}
