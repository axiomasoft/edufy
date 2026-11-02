<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\School;

/** School membership facts consumed by AI; the selector alone grants no authority. */
final readonly class SchoolMembershipData
{
    /**
     * @param  list<string>  $positions
     * @param  list<string>  $homeroomClassIds
     * @param  list<string>  $teachingClassIds
     */
    public function __construct(public bool $student, public bool $parent, public array $positions, public array $homeroomClassIds,
        public bool $staffVerified = false, public array $teachingClassIds = []) {}

    public function hasMembership(): bool
    {
        return $this->student || $this->parent || $this->positions !== [];
    }
}
