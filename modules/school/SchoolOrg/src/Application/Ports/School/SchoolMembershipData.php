<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\School;

/** Local consumer of Contingent/Contracts/SchoolMembershipData inside cell school. */
final readonly class SchoolMembershipData
{
    /**
     * @param  list<string>  $positions
     * @param  list<string>  $homeroomClassIds
     */
    public function __construct(public bool $student, public bool $parent, public array $positions, public array $homeroomClassIds) {}

    public function hasMembership(): bool
    {
        return $this->student || $this->parent || $this->positions !== [];
    }
}
