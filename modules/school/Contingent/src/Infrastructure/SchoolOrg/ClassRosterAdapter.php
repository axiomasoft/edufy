<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\SchoolOrg;

use Contingent\Contracts\ClassRosterIntervalsReader as ContingentRosters;
use SchoolOrg\Contracts\ClassRosterIntervals;
use SchoolOrg\Contracts\ClassRosterIntervalsReader;
use SchoolOrg\Contracts\ClassTermContext;

final readonly class ClassRosterAdapter implements ClassRosterIntervalsReader
{
    public function __construct(private ContingentRosters $rosters) {}

    public function read(ClassTermContext $context, string $actorId, ?string $expectedRevision = null, int $rowLimit = 10000): ClassRosterIntervals
    {
        $roster = $this->rosters->read($context, $actorId, $expectedRevision, $rowLimit);

        return new ClassRosterIntervals($roster->context, $roster->intervals, $roster->revision, $roster->observedAt, $roster->fetchedAt);
    }
}
