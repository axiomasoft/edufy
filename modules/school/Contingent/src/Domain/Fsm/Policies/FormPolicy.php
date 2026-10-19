<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Policies;

final readonly class FormPolicy
{
    public function __construct(private CanManageSchoolTransition $staff) {}

    /** @param array<string, mixed> $subject */
    public function manage(?string $actorId, array $subject): bool
    {
        return $this->staff->staff(actorId: $actorId, snapshot: $subject);
    }
}
