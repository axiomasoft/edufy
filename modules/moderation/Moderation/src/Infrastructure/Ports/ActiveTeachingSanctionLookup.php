<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Ports;

use Illuminate\Support\Facades\DB;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Enums\SanctionStatus;
use Moderation\Infrastructure\Composition\OwnerAdmission;

/** The only authorised cross-school sanction lookup for D246 port adapters. */
final class ActiveTeachingSanctionLookup
{
    public function hasBlockingSanction(string $userId): bool
    {
        OwnerAdmission::require('moderation.infrastructure.ports.activeteachingsanctionlookup.hasBlockingSanction');

        return DB::table('mod_sanctions')
            ->where('user_id', $userId)
            ->where('status', SanctionStatus::Active->value)
            ->whereIn('kind', [SanctionKind::TeachingSuspension->value, SanctionKind::PlatformBan->value])
            ->exists();
    }

    /** Same cross-school, active-status policy as hasBlockingSanction; dates do not override owner status. */
    public function blockingSanctionIds(string $userId): array
    {
        OwnerAdmission::require('moderation.infrastructure.ports.activeteachingsanctionlookup.hasBlockingSanction');

        return DB::table('mod_sanctions')
            ->where('user_id', $userId)
            ->where('status', SanctionStatus::Active->value)
            ->whereIn('kind', [SanctionKind::TeachingSuspension->value, SanctionKind::PlatformBan->value])
            ->orderBy('id')
            ->pluck('id')->all();
    }
}
