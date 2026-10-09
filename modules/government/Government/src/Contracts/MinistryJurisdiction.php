<?php

declare(strict_types=1);

namespace Government\Contracts;

use DateTimeInterface;

interface MinistryJurisdiction
{
    public function isSchoolUnderMinistry(
        string $ministryId,
        string $schoolId,
        ?DateTimeInterface $on = null,
    ): bool;

    public function seeLevel(
        MinistryVisibilityTarget $target,
        bool $schoolInJurisdiction,
    ): MinistrySeeLevel;
}
