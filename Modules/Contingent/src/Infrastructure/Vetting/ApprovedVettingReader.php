<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Vetting;

use Contingent\Domain\Models\StaffVerification;

/**
 * The only authorised cross-school vetting lookup.
 *
 * It exposes no staff data: only a prior approved verification belonging to
 * the applicant and not to the target school can be reused by the FSM.
 */
final class ApprovedVettingReader
{
    public function forApplicantOutsideSchool(string $userId, string $schoolId): ?StaffVerification
    {
        return StaffVerification::withoutGlobalScopes()
            ->where('school_id', '!=', $schoolId)
            ->where('status', 'approved')
            ->whereHas('schoolStaff', fn ($query) => $query->withoutGlobalScopes()->where('user_id', $userId))
            ->first();
    }
}
