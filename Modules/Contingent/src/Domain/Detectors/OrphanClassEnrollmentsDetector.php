<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Contingent\Application\Support\TypedArray;
use Contingent\Domain\Models\StudentEnrollment;
use Illuminate\Database\Query\Builder;
use Platform\Infrastructure\Tenancy\BelongsToSchoolScope;

final readonly class OrphanClassEnrollmentsDetector
{
    /** @return list<string> */
    public function ids(): array
    {
        return TypedArray::stringList(
            StudentEnrollment::withoutGlobalScope(BelongsToSchoolScope::class)
                ->where('idt_student_enrollments.is_active', true)
                ->whereNotExists(function (Builder $query): void {
                    $query->select('school_enrollment.id')
                        ->from('idt_school_enrollments as school_enrollment')
                        ->whereColumn('school_enrollment.student_id', 'idt_student_enrollments.student_id')
                        ->whereColumn('school_enrollment.school_id', 'idt_student_enrollments.school_id')
                        ->whereIn('school_enrollment.status', ['active', 'academic_leave']);
                })
                ->orderBy('idt_student_enrollments.id')
                ->pluck('idt_student_enrollments.id')
        );
    }
}
