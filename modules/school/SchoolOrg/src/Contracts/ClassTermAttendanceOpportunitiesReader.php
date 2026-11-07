<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/**
 * Owning Journal reader for exact class-term attendance opportunities and 5-status + unmarked counts (I02 M7).
 */
interface ClassTermAttendanceOpportunitiesReader
{
    public function observe(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedRevision = null,
        ?string $parityRule = null,
        int $rowLimit = 10000,
    ): ClassTermAttendanceOpportunities;

    public function readQualified(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedRevision = null,
        ?string $parityRule = null,
        int $rowLimit = 10000,
    ): ClassTermAttendanceOpportunities;
}
