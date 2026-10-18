<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\School\ClassTeachingReader;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class SchoolClassTeachingReader implements ClassTeachingReader
{
    public function teaches(string $userId, string $classId): bool
    {
        throw new CapabilityUnavailable('community.school.class_teaching_reader.teaches', 'school', 'pending:community.school.class_teaching_reader.teaches');
    }
}
