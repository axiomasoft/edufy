<?php

declare(strict_types=1);

namespace Government\Authorization;

use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;

/**
 * Ministry-owned rule "an active, unexpired, verified membership grants the ministry official role".
 * A2.5: the AzGuard 0.5 GrantSource integration (permissionsFor/priority via Context + ClassRoleGrantSource) was removed —
 * AzGuard 0.6 (pinned HEAD) has no such API; the gov panel grant wiring is rebuilt in B2.1 (MinistryAuthorization port, fail-closed now).
 */
final readonly class MinistryContextualRoleGrantSource
{
    public function membershipGrantsRole(MinistryStaff $membership): bool
    {
        $membership = MinistryStaff::query()->find($membership->id);
        if ($membership === null || ! $membership->is_active) {
            return false;
        }

        if ($membership->revoked_at !== null) {
            return false;
        }

        return $membership->expires_at !== null
            && $membership->expires_at->toDateString() >= today()->toDateString()
            && $membership->verification_id !== null
            && MinistryStaffVerification::query()->whereKey($membership->verification_id)
                ->where('user_id', $membership->user_id)->where('ministry_id', $membership->ministry_id)
                ->where('status', 'approved')->exists();
    }
}
