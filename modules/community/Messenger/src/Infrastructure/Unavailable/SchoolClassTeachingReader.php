<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\School\ClassTeachingReader;

/** A2.5: school capability is not available in the community service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolClassTeachingReader implements ClassTeachingReader
{
    public function teaches(string $userId, string $classId): bool
    {
        throw new CapabilityUnavailable('community.school.class_teaching_reader.teaches', 'school', 'pending:community.school.class_teaching_reader.teaches');
    }
}
