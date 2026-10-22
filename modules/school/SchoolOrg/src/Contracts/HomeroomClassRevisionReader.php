<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use Carbon\CarbonImmutable;

/** Source revision of the homeroom facts: the newest updated_at of the classes {@see HomeroomClassReader::forStaff} reads. */
interface HomeroomClassRevisionReader
{
    /** @param list<string> $staffIds */
    public function latestUpdateForStaff(array $staffIds): ?CarbonImmutable;
}
