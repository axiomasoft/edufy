<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Government;

use Analytics\Contracts\GovernmentSchoolFacts;
use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Contingent\Contracts\GovernmentContingentFactsReader;
use SchoolOrg\Contracts\SchoolClassGroupReadPort;

/** school-side implementation of the Government read capability. */
final readonly class GovernmentSchoolFactsReader implements GovernmentSchoolFacts
{
    public function __construct(
        private ?GovernmentContingentFactsReader $contingent = null,
        private ?SchoolClassGroupReadPort $schoolOrg = null,
    ) {}

    public function dailyFacts(string $schoolId, string $day): array
    {
        $analytics = SchoolAnalyticsDaily::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereDate(column: 'date', operator: '=', value: $day)
            ->first();

        $contingent = $this->contingent();
        $schoolOrg = $this->schoolOrg();
        $academicYear = $this->academicYearOn($schoolId, $day);

        return [
            'attendance_rate' => $analytics?->attendance_rate,
            'avg_mark' => $analytics?->avg_mark,
            'students_active_by_class' => $contingent->activeClassCounts($schoolId, $day),
            'classes_count' => $schoolOrg->classesCountForAcademicYear($schoolId, $academicYear['id'] ?? null),
            'staff_active_count' => $contingent->activeStaffCount($schoolId, $day),
        ];
    }

    public function academicYearOn(string $schoolId, string $date): ?array
    {
        return $this->schoolOrg()->academicYearOn($schoolId, $date);
    }

    public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array
    {
        $snapshot = $this->contingent()->contingentSnapshot($schoolId, $snapshotDate, $yearStart);
        $studentsByGrade = [];
        if ($snapshot['class_ids'] !== []) {
            $gradeByClass = $this->schoolOrg()->gradesByClassIds($schoolId, $snapshot['class_ids']);
            foreach ($snapshot['class_ids'] as $classId) {
                $grade = $this->gradeLabel($gradeByClass[$classId] ?? null);
                $studentsByGrade[$grade] = ($studentsByGrade[$grade] ?? 0) + 1;
            }
        }

        return [
            'students_total' => $snapshot['students_total'],
            'students_by_grade' => $studentsByGrade,
            'admissions_count' => $snapshot['admissions_count'],
            'withdrawals_count' => $snapshot['withdrawals_count'],
            'graduates_count' => $snapshot['graduates_count'],
            'staff_total' => $snapshot['staff_total'],
        ];
    }

    public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        return $this->contingent()->reportCounts($schoolId, $academicYearId, $snapshotDate, $yearStart);
    }

    private function contingent(): GovernmentContingentFactsReader
    {
        return $this->contingent ?? app(GovernmentContingentFactsReader::class);
    }

    private function schoolOrg(): SchoolClassGroupReadPort
    {
        return $this->schoolOrg ?? app(SchoolClassGroupReadPort::class);
    }

    private function gradeLabel(mixed $grade): string
    {
        if (is_int($grade)) {
            return (string) $grade;
        }
        if (is_string($grade) && $grade !== '') {
            return $grade;
        }

        return 'unknown';
    }
}
