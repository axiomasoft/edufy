<?php

declare(strict_types=1);

namespace Contingent\Contracts;

use SchoolOrg\Contracts\ClassTermContext;

interface ClassRosterIntervalsReader
{
    /** Current retained enrollment facts for historical dates, not proof of complete history. */
    public function read(ClassTermContext $context, string $actorId, ?string $expectedRevision = null, int $rowLimit = 10000): ClassRosterIntervals;
}
