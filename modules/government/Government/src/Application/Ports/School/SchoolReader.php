<?php

declare(strict_types=1);

namespace Government\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/SchoolReader (owner: school); disposition pending:C1.1 (A2.5). */
interface SchoolReader
{
    public function get(string $schoolId): ?SchoolData;
}
