<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface ClassTermGroupMembershipIntervalsReader
{
    public function read(ClassTermContext $context, string $actorId, ?string $expectedRevision = null, ?string $expectedTeachingRevision = null, int $rowLimit = 10000): ClassTermGroupMembershipIntervals;
}
