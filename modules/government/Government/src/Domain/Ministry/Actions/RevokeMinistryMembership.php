<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Actions;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Contracts\MinistryVettingProcess;
use Government\Domain\Models\MinistryStaff;

final readonly class RevokeMinistryMembership
{
    public function __construct(private MinistryVettingProcess|\Closure|null $process = null)
    {
        RuntimeOwnerAdmission::requireFor('government.membership.expire', null);
    }

    public function execute(MinistryStaff $membership, string $actorId): MinistryStaff
    {
        RuntimeOwnerAdmission::requireFor('government.membership.expire', null);
        $this->process->fire(edge: 'gov_vetting.revoke', verificationId: $membership->verification_id ?? throw new \LogicException('Membership lacks verification.'),
            payload: [], actorId: $actorId);

        return $membership->fresh() ?? throw new \LogicException('Membership disappeared.');
    }
}
