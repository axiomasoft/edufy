<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\School;

/** A2.5 consumer port (school capability, pending:C1.1): school id of a class (replaces a direct SchoolOrg SchoolClass query) */
interface ClassDirectory
{
    public function schoolIdOfClass(string $classId): ?string;
}
