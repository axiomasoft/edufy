<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Contingent\Application\Support\TypedArray;
use Illuminate\Support\Facades\DB;

final readonly class DuplicateVerificationDetector
{
    /** @return list<string> */
    public function schoolStaffIds(): array
    {
        return TypedArray::stringList(
            DB::table('idt_staff_verifications')
                ->select('school_staff_id')
                ->whereNotIn('status', ['approved', 'rejected', 'withdrawn'])
                ->groupBy('school_staff_id')
                ->havingRaw('COUNT(*) > 1')
                ->orderBy('school_staff_id')
                ->pluck('school_staff_id')
        );
    }
}
