<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\Identity;

/** Local consumer copy of Contingent/Contracts/SchoolMembershipData (owner: school); delegated locally inside cell school. */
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
