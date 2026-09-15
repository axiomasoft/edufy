<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Illuminate\Support\Facades\DB;

final readonly class OrphanClassEnrollmentsDetector
{
    /** @return list<string> */
    public function ids(): array
    {
        return DB::table('idt_student_enrollments as class_enrollment')
            ->where('class_enrollment.is_active', true)
            ->whereNotExists(fn ($query) => $query->select('school_enrollment.id')
                ->from('idt_school_enrollments as school_enrollment')
                ->whereColumn('school_enrollment.student_id', 'class_enrollment.student_id')
                ->whereColumn('school_enrollment.school_id', 'class_enrollment.school_id')
                ->whereIn('school_enrollment.status', ['active', 'academic_leave']))
            ->orderBy('class_enrollment.id')
            ->pluck('class_enrollment.id')
            ->all();
    }
}
