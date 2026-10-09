<?php

declare(strict_types=1);

namespace Messenger\Application\Policies;

use Carbon\CarbonImmutable;
use Identity\Domain\Models\User;
use Messenger\Contracts\GateDecision;
use Messenger\Contracts\GateDenyCode;

final readonly class AgeGate
{
    public function check(?int $minTargetAge, string $targetUserId): GateDecision
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.application.policies.agegate.check');
        if ($minTargetAge === null) {
            return GateDecision::allow();
        }

        $birthDate = User::query()->whereKey($targetUserId)->value('birth_date');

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
