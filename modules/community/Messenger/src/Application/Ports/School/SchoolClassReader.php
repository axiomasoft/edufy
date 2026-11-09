<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\School;

/** School class facts in the explicit school of the gate context. */
interface SchoolClassReader
{
    public function get(string $classId, string $schoolId): ?SchoolClassData;
}
