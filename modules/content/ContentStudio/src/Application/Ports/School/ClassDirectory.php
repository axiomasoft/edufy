<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\School;

/** School consumer port: resolve the school id of a class through the owning protocol instead of a direct SchoolOrg SchoolClass query. */
interface ClassDirectory
{
    public function schoolIdOfClass(string $classId): ?string;
}
