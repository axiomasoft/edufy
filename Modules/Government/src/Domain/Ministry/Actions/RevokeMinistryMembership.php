<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Actions;

use Government\Contracts\MinistryVettingProcess;
use Government\Domain\Models\MinistryStaff;

final readonly class RevokeMinistryMembership
{
    public function __construct(private MinistryVettingProcess $process) {}

    public function execute(MinistryStaff $membership, string $actorId): MinistryStaff
    {
        $this->process->fire(edge: 'gov_vetting.revoke', verificationId: $membership->verification_id ?? throw new \LogicException('Membership lacks verification.'),
            payload: [], actorId: $actorId);

        return $membership->fresh() ?? throw new \LogicException('Membership disappeared.');
    }
}
