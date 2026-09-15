<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Illuminate\Support\Facades\DB;

final readonly class LeaveRosterLeakDetector
{
    /** @return list<string> */
    public function classEnrollmentIds(): array
    {
        return DB::table('idt_student_enrollments as class_enrollment')
            ->join('idt_school_enrollments as school_enrollment', function ($join): void {
                $join->on('school_enrollment.student_id', '=', 'class_enrollment.student_id')
                    ->on('school_enrollment.school_id', '=', 'class_enrollment.school_id');
            })
            ->where('class_enrollment.is_active', true)
            ->where('school_enrollment.status', 'academic_leave')
            ->orderBy('class_enrollment.id')
            ->pluck('class_enrollment.id')
            ->all();
    }
}
