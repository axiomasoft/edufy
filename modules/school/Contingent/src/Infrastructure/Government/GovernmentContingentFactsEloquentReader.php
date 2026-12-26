<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Government;

use Contingent\Contracts\GovernmentContingentFactsReader;
use Contingent\Domain\Enums\EnrollmentEntryBasis;
use Contingent\Domain\Enums\EnrollmentExitBasis;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final readonly class GovernmentContingentFactsEloquentReader implements GovernmentContingentFactsReader
{
    public function activeClassCounts(string $schoolId, string $day): array
    {
        $byClass = [];
        $enrollments = StudentEnrollment::query()->where('school_id', $schoolId)->where('enrolled_at', '<=', $day)
            ->select(['class_id', DB::raw('COUNT(*) AS active_count')])->groupBy('class_id');
        $activeAt = (clone $enrollments)->whereNull('left_at')->get()
            ->concat((clone $enrollments)->where('left_at', '>', $day)->get());
        foreach ($activeAt as $row) {
            $key = (string) $row->class_id;
            $byClass[$key] = ($byClass[$key] ?? 0) + (int) $row->getAttribute('active_count');
        }

        return $byClass;
    }

    public function activeStaffCount(string $schoolId, string $snapshotDate): int
    {
        return $this->staffAt($schoolId, $snapshotDate)->count();
    }

    public function contingentSnapshot(string $schoolId, string $snapshotDate, string $yearStart): array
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

        $classIds = [];
        if ($studentIds !== []) {
            $classEnrollments = StudentEnrollment::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->whereIn('student_id', $studentIds)
                ->where(column: 'enrolled_at', operator: '<=', value: $snapshotDate);
            $classIds = array_values(array_map('strval', (clone $classEnrollments)
                ->whereNull('left_at')
                ->pluck('class_id')
                ->merge((clone $classEnrollments)
                    ->where(column: 'left_at', operator: '>', value: $snapshotDate)
                    ->pluck('class_id'))
                ->all()));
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
            'class_ids' => $classIds,
            'admissions_count' => $admissionsCount,
            'withdrawals_count' => $withdrawalsCount,
            'graduates_count' => $graduatesCount,
            'staff_total' => $this->staffAt($schoolId, $snapshotDate)->count(),
        ];
    }

    public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        $certificates = EducationDocument::query()->where('school_id', $schoolId)
            ->where('academic_year_id', $academicYearId)->where('doc_kind', 'certificate')
            ->whereBetween('issued_on', [$yearStart, $snapshotDate]);
        $staff = ['qualification_category' => [], 'education_level' => []];
        foreach ($this->staffAt($schoolId, $snapshotDate) as $row) {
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

        return $employed->filter(fn (SchoolStaff $row): bool => $row->hired_at !== null && $row->hired_at->toDateString() <= $snapshotDate);
    }
}
