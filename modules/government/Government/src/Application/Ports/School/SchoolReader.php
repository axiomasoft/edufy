<?php

declare(strict_types=1);

namespace Government\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/SchoolReader (owner: school); calls stay within the school owner boundary. */
interface SchoolReader
{
    public function get(string $schoolId): ?SchoolData;
}
