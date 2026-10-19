<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Contingent\Application\Support\TypedArray;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class OrphanClassEnrollmentsDetector
{
    /** @return list<string> */
    public function ids(): array
    {
        return TypedArray::stringList(
            DB::table('idt_student_enrollments')
                ->where('is_active', true)
                ->whereNotExists(function (Builder $query): void {
                    $query->select('school_enrollment.id')
                        ->from('idt_school_enrollments as school_enrollment')
                        ->whereColumn('school_enrollment.student_id', 'idt_student_enrollments.student_id')
                        ->whereColumn('school_enrollment.school_id', 'idt_student_enrollments.school_id')
                        ->whereIn('school_enrollment.status', ['active', 'academic_leave']);
                })
                ->orderBy('id')
                ->pluck('id')
        );
    }
}
