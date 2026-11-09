<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface ClassTermTeachingReader
{
    public function read(ClassTermContext $context, string $actorId, ?string $expectedRevision = null, int $rowLimit = 10000): ClassTermTeachingSnapshot;
}
