<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Illuminate\Support\Facades\DB;

final readonly class UnverifiedActiveStaffDetector
{
    /** @return list<string> */
    public function schoolStaffIds(): array
    {
        return DB::table('idt_school_staff as staff')
            ->where('staff.is_active', true)
            ->whereNotExists(fn ($query) => $query->select('verification.id')
                ->from('idt_staff_verifications as verification')
                ->whereColumn('verification.school_staff_id', 'staff.id')
                ->where('verification.status', 'approved'))
            ->orderBy('staff.id')
            ->pluck('staff.id')
            ->all();
    }
}
