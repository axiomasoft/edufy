<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Government;

use Analytics\Contracts\GovernmentSchoolFacts;
use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Contingent\Domain\Enums\EnrollmentEntryBasis;
use Contingent\Domain\Enums\EnrollmentExitBasis;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\SchoolClass;

/** A2.5: school-side implementation of the Government read capability (queries moved verbatim from Government). */
final readonly class GovernmentSchoolFactsReader implements GovernmentSchoolFacts
{
    public function dailyFacts(string $schoolId, string $day): array
    {
        $analytics = SchoolAnalyticsDaily::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereDate(column: 'date', operator: '=', value: $day)
            ->first();

        $byClass = [];
        foreach (StudentEnrollment::query()
            ->select(columns: ['class_id', DB::raw('COUNT(*) AS active_count')])
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'is_active', operator: '=', value: true)
            ->groupBy('class_id')
            ->get() as $row) {
            $count = $row->getAttribute('active_count');
            if (! is_numeric($count)) {
                throw new \UnexpectedValueException('Active class count must be numeric.');
            }
            $byClass[(string) $row->class_id] = (int) $count;
        }

        return [
            'attendance_rate' => $analytics?->attendance_rate,
            'avg_mark' => $analytics?->avg_mark,
            'students_active_by_class' => $byClass,
            'classes_count' => SchoolClass::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'is_active', operator: '=', value: true)
                ->count(),
            'staff_active_count' => SchoolStaff::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'is_active', operator: '=', value: true)
                ->count(),
        ];
    }

    public function academicYearOn(string $schoolId, string $date): ?array
    {
        $year = AcademicYear::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'starts_on', operator: '<=', value: $date)
            ->where(column: 'ends_on', operator: '>=', value: $date)
            ->first();

        return $year === null ? null : ['id' => (string) $year->id, 'name' => (string) $year->name, 'starts_on' => $year->starts_on->toDateString()];
    }

    public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array
    {
        $studentsTotal = SchoolEnrollment::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'enrolled_at', operator: '<=', value: $snapshotDate)
            ->whereNull('left_at')
            ->count()
            + SchoolEnrollment::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'enrolled_at', operator: '<=', value: $snapshotDate)
                ->where(column: 'left_at', operator: '>', value: $snapshotDate)
                ->count();

        $studentIds = SchoolEnrollment::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'enrolled_at', operator: '<=', value: $snapshotDate)
            ->whereNull('left_at')
            ->pluck('student_id')
            ->merge(
                SchoolEnrollment::query()
                    ->where(column: 'school_id', operator: '=', value: $schoolId)
                    ->where(column: 'enrolled_at', operator: '<=', value: $snapshotDate)
                    ->where(column: 'left_at', operator: '>', value: $snapshotDate)
                    ->pluck('student_id'),
            )
            ->unique()
            ->all();
        $studentsByGrade = [];
        if ($studentIds !== []) {
            $classEnrollments = StudentEnrollment::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->whereIn('student_id', $studentIds)
                ->where(column: 'enrolled_at', operator: '<=', value: $snapshotDate);
            $classIds = (clone $classEnrollments)
                ->whereNull('left_at')
                ->pluck('class_id')
                ->merge((clone $classEnrollments)
                    ->where(column: 'left_at', operator: '>', value: $snapshotDate)
                    ->pluck('class_id'))
                ->all();

            if ($classIds !== []) {
                $gradeByClass = SchoolClass::query()
                    ->where(column: 'school_id', operator: '=', value: $schoolId)
                    ->whereIn('id', $classIds)
                    ->pluck('grade', 'id');

                foreach ($classIds as $classId) {
                    $grade = $this->gradeLabel($gradeByClass[$classId] ?? null);
                    $studentsByGrade[$grade] = ($studentsByGrade[$grade] ?? 0) + 1;
                }
            }
        }

        $admissionsCount = SchoolEnrollment::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereBetween('enrolled_at', [$yearStart, $snapshotDate])
            ->whereIn('entry_basis', [
                EnrollmentEntryBasis::Initial->value,
                EnrollmentEntryBasis::TransferIn->value,
                EnrollmentEntryBasis::ReEnrollment->value,
            ])
            ->count();

        $withdrawalsCount = SchoolEnrollment::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereBetween('left_at', [$yearStart, $snapshotDate])
            ->where(column: 'exit_basis', operator: '!=', value: EnrollmentExitBasis::Graduation->value)
            ->count();

        $graduatesCount = SchoolEnrollment::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereBetween('left_at', [$yearStart, $snapshotDate])
            ->where(column: 'exit_basis', operator: '=', value: EnrollmentExitBasis::Graduation->value)
            ->count();

        return [
            'students_total' => $studentsTotal,
            'students_by_grade' => $studentsByGrade,
            'admissions_count' => $admissionsCount,
            'withdrawals_count' => $withdrawalsCount,
            'graduates_count' => $graduatesCount,
            'staff_total' => $this->staffAt(schoolId: $schoolId, snapshotDate: $snapshotDate)->count(),
        ];
    }

    public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        $certificates = EducationDocument::query()->where('school_id', $schoolId)
            ->where('academic_year_id', $academicYearId)->where('doc_kind', 'certificate')
            ->whereBetween('issued_on', [$yearStart, $snapshotDate]);
        $staff = ['qualification_category' => [], 'education_level' => []];
        foreach ($this->staffAt(schoolId: $schoolId, snapshotDate: $snapshotDate) as $row) {
            $category = $row->qualification_category ?? 'unknown';
            if ($row->category_assigned_on !== null && $row->category_assigned_on->toDateString() > $snapshotDate) {
                $category = 'unknown';
            }
            $education = $row->education_level ?? 'unknown';
            $staff['qualification_category'][$category] = ($staff['qualification_category'][$category] ?? 0) + 1;
            $staff['education_level'][$education] = ($staff['education_level'][$education] ?? 0) + 1;
        }

        return [
            'certificates_issued_count' => (clone $certificates)->count(),
            'certificates_with_honors_count' => $certificates->where('with_honors', true)->count(),
            'staff_by_category' => $staff,
        ];
    }

    /** @return Collection<int, SchoolStaff> */
    private function staffAt(string $schoolId, string $snapshotDate): Collection
    {
        $staff = SchoolStaff::query()->where('school_id', $schoolId);
        $employed = (clone $staff)->whereNull('fired_at')->get()
            ->merge((clone $staff)->where('fired_at', '>', $snapshotDate)->get());

        return $employed->filter(fn (SchoolStaff $row): bool => $row->hired_at === null || $row->hired_at->toDateString() <= $snapshotDate);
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
