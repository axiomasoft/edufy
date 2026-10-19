<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/ClassTeachingReader (owner: school); owning school protocol unavailable. */
interface ClassTeachingReader
{
    public function teaches(string $userId, string $classId): bool;
}
