<?php

declare(strict_types=1);

namespace Messenger\Application\Policies;

use Messenger\Application\Ports\Identity\AccountFacts;
use Messenger\Contracts\GateDecision;
use Messenger\Contracts\GateDenyCode;
use Messenger\Infrastructure\Composition\OwnerAdmission;

final readonly class AgeGate
{
    public function check(?int $minTargetAge, string $targetUserId): GateDecision
    {
        OwnerAdmission::require('community.application.policies.agegate.check');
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
