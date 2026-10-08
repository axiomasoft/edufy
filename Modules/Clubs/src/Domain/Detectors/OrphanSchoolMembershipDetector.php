<?php

declare(strict_types=1);

namespace Clubs\Domain\Detectors;

use Clubs\Infrastructure\Composition\AcademyAdmission;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class OrphanSchoolMembershipDetector
{
    /** @return list<string> */
    public function memberIds(): array
    {
        AcademyAdmission::require('academy.detectors.school_enrollment');
        return ModelSnapshot::stringList(DB::table('org_club_members as membership')
            ->where('membership.status', 'active')
            ->whereNotNull('membership.school_id')
            ->whereNotExists(function (Builder $query): void {
                $query->select('school_enrollment.id')
                    ->from('idt_school_enrollments as school_enrollment')
                    ->whereColumn('school_enrollment.student_id', 'membership.student_id')
                    ->whereColumn('school_enrollment.school_id', 'membership.school_id')
                    ->whereIn('school_enrollment.status', ['active', 'academic_leave']);
            })
            ->orderBy('membership.id')
            ->pluck('membership.id')
            ->all());
    }
}
