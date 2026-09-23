<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Policies;

final readonly class LeavePolicy
{
    public function __construct(private CanManageSchoolTransition $transitions) {}

    /** @param array<string, mixed> $subject */
    public function manage(?string $actorId, array $subject): bool
    {
        return $this->transitions->staff(actorId: $actorId, snapshot: $subject);
    }
}
