<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Vetting;

use Contingent\Domain\Models\StaffVerification;
use Illuminate\Support\Facades\DB;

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
        $row = DB::table('idt_staff_verifications as verification')
            ->join('idt_school_staff as staff', 'staff.id', '=', 'verification.school_staff_id')
            ->where('verification.school_id', '!=', $schoolId)
            ->where('verification.status', 'approved')
            ->where('staff.user_id', $userId)
            ->orderBy('verification.id')
            ->first('verification.*');

        if ($row === null) {
            return null;
        }

        $verification = new StaffVerification;
        $verification->setRawAttributes((array) $row, true);
        $verification->exists = true;

        return $verification;
    }
}
