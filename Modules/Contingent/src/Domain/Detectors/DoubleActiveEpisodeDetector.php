<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Contingent\Application\Support\TypedArray;
use Contingent\Domain\Models\SchoolEnrollment;
use Illuminate\Database\Query\JoinClause;

final readonly class DoubleActiveEpisodeDetector
{
    /** @return list<string> */
    public function ids(): array
    {
        $duplicates = SchoolEnrollment::query()
            ->select(['student_id', 'school_id'])
            ->whereIn('status', ['active', 'academic_leave'])
            ->groupBy(['student_id', 'school_id'])
            ->havingRaw('COUNT(*) > 1');

        return TypedArray::stringList(
            SchoolEnrollment::query()
                ->joinSub($duplicates, 'duplicate', function (JoinClause $join): void {
                    $join->on('duplicate.student_id', '=', 'idt_school_enrollments.student_id')
                        ->on('duplicate.school_id', '=', 'idt_school_enrollments.school_id');
                })
                ->whereIn('idt_school_enrollments.status', ['active', 'academic_leave'])
                ->orderBy('idt_school_enrollments.id')
                ->pluck('idt_school_enrollments.id')
        );
    }
}
