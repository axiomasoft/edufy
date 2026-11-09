<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use Carbon\CarbonImmutable;

final readonly class TeachingClassesData
{
    /** @param list<string> $classIds Sorted unique class ids; $latestUpdate is the newest updated_at of the source rows, null when there are none. */
    public function __construct(public array $classIds, public ?CarbonImmutable $latestUpdate) {}
}
