<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\School\ClassDirectory;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class SchoolClassDirectory implements ClassDirectory
{
    public function schoolIdOfClass(string $classId): ?string
    {
        throw new CapabilityUnavailable('content.school.class_directory.schoolIdOfClass', 'school', 'pending:content.school.class_directory.schoolIdOfClass');
    }
}
