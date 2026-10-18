<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\School\ClassDirectory;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: school capability is not available in the content service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolClassDirectory implements ClassDirectory
{
    public function schoolIdOfClass(string $classId): ?string
    {
        throw new CapabilityUnavailable('content.school.class_directory.schoolIdOfClass', 'school', 'pending:content.school.class_directory.schoolIdOfClass');
    }
}
