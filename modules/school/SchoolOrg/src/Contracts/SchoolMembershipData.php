<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use Carbon\CarbonImmutable;

final readonly class SchoolMembershipData
{
    /**
     * @param  list<string>  $positions
     * @param  list<string>  $homeroomClassIds
     */
    public function __construct(
        public bool $student,
        public bool $parent,
        public array $positions,
        public array $homeroomClassIds,
        public ?CarbonImmutable $latestUpdate = null,
    ) {}

    public function hasMembership(): bool
    {
        return $this->student || $this->parent || $this->positions !== [];
    }
}
