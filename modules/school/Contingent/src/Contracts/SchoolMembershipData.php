<?php

declare(strict_types=1);

namespace Contingent\Contracts;

use Carbon\CarbonImmutable;

/** School-owned membership facts exposed to local consumers. */
final readonly class SchoolMembershipData
{
    /**
     * @param  list<string>  $positions
     * @param  list<string>  $homeroomClassIds
     * @param  CarbonImmutable|null  $latestUpdate  Newest updated_at of the local membership rows (enrollments, active staff, homeroom classes) the facts were derived from; null when none.
     */
    public function __construct(public bool $student, public bool $parent, public array $positions, public array $homeroomClassIds, public ?CarbonImmutable $latestUpdate = null) {}

    public function hasMembership(): bool
    {
        return $this->student || $this->parent || $this->positions !== [];
    }
}
