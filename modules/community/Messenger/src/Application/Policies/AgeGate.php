<?php

declare(strict_types=1);

namespace Messenger\Application\Policies;

use Carbon\CarbonImmutable;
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

        $birthDate = app(AccountFacts::class)->birthDate($targetUserId);

        if ($birthDate === null) {
            return GateDecision::deny(code: GateDenyCode::AgeUnknown);
        }
        if (! is_string($birthDate) && ! $birthDate instanceof \DateTimeInterface) {
            return GateDecision::deny(code: GateDenyCode::AgeUnknown);
        }

        $age = CarbonImmutable::parse($birthDate)->age;

        if ($age < $minTargetAge) {
            return GateDecision::deny(code: GateDenyCode::AgeGateTarget);
        }

        return GateDecision::allow();
    }
}
