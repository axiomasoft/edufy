<?php

declare(strict_types=1);

namespace Clubs\Domain\Detectors;

use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class WrongVerificationPointerDetector
{
    /** @return list<string> */
    public function staffIds(): array
    {
        return ModelSnapshot::stringList(DB::table('org_club_staff as staff')
            ->join('org_club_staff_verifications as verification', 'verification.id', '=', 'staff.verification_id')
            ->whereNotNull('staff.verification_id')
            ->whereColumn('verification.club_staff_id', '!=', 'staff.id')
            ->orderBy('staff.id')
            ->pluck('staff.id')
            ->all());
    }
}
