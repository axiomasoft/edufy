<?php

declare(strict_types=1);

namespace Government\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/SchoolMinistryDenormWriter (owner: school); disposition pending:C1.1 (A2.5). */
interface SchoolMinistryDenormWriter
{
    public function updateMinistry(string $schoolId, string $ministryId): void;
}
