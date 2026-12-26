<?php

declare(strict_types=1);

namespace Messenger\Application\Policies;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Messenger\Application\Ports\Identity\AccountFacts;
use Messenger\Contracts\GateDecision;
use Messenger\Contracts\GateDenyCode;

final readonly class AgeGate
{
    public function check(?int $minTargetAge, string $targetUserId): GateDecision
    {
        RuntimeOwnerAdmission::requireFor('community.application.policies.agegate.check', 'community');
        if ($minTargetAge === null) {
            return GateDecision::allow();
        }

        $age = app(AccountFacts::class)->ageYears($targetUserId);

        if ($age === null) {
            return GateDecision::deny(code: GateDenyCode::AgeUnknown);
        }

        if ($age < $minTargetAge) {
            return GateDecision::deny(code: GateDenyCode::AgeGateTarget);
        }

        return GateDecision::allow();
    }
}
