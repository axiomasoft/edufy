<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use SchoolOrg\Contracts\SchoolClassReader;
use SchoolOrg\Domain\Models\SchoolClass;

final class SchoolClassEloquentReader implements SchoolClassReader
{
    public function get(string $classId): ?array
    {
        return SchoolClass::query()->find($classId)?->getAttributes();
    }
}
