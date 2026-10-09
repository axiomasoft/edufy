<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/ClassTeachingReader (owner: school); disposition pending:C1.1 (A2.5). */
interface ClassTeachingReader
{
    public function teaches(string $userId, string $classId): bool;
}
