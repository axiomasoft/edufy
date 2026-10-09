<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Contingent\Application\Support\TypedArray;
use Contingent\Domain\Models\StudentEnrollment;
use Illuminate\Database\Query\JoinClause;

final readonly class StatusFlagMismatchDetector
{
    /** @return list<string> Active class rows whose matching school episode is left. */
    public function classEnrollmentIds(): array
    {
        return TypedArray::stringList(
            StudentEnrollment::query()
                ->join('idt_school_enrollments as school_enrollment', function (JoinClause $join): void {
                    $join->on('school_enrollment.student_id', '=', 'idt_student_enrollments.student_id')
                        ->on('school_enrollment.school_id', '=', 'idt_student_enrollments.school_id');
                })
                ->where('idt_student_enrollments.is_active', true)
                ->where('school_enrollment.status', 'left')
                ->orderBy('idt_student_enrollments.id')
                ->pluck('idt_student_enrollments.id')
        );
    }
}
