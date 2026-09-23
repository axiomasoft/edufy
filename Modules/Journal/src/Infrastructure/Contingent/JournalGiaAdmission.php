<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Contingent;

use Contingent\Contracts\GiaAdmission as GiaAdmissionPort;
use Journal\Domain\Models\GiaAdmission;

final readonly class JournalGiaAdmission implements GiaAdmissionPort
{
    public function isAdmitted(string $studentId, string $academicYearId, string $level): bool
    {
        return GiaAdmission::query()
            ->where(column: 'student_id', operator: '=', value: $studentId)
            ->where(column: 'academic_year_id', operator: '=', value: $academicYearId)
            ->where(column: 'level', operator: '=', value: $level)
            ->where(column: 'status', operator: '=', value: 'admitted')
            ->exists();
    }
}
