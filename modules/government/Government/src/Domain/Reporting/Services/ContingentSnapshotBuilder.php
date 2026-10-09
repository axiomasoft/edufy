<?php

declare(strict_types=1);

namespace Government\Domain\Reporting\Services;

use Government\Infrastructure\Composition\GovernmentAdmission;

use Contingent\Domain\Enums\EnrollmentEntryBasis;
use Contingent\Domain\Enums\EnrollmentExitBasis;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use DateTimeImmutable;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Reporting\ContingentFormRevision;
use Government\Domain\Reporting\Schema\PayloadSchemaValidator;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Illuminate\Database\Eloquent\Collection;
use Journal\Contracts\SchoolAttestationCountsReader;
use Platform\Contracts\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class ContingentSnapshotBuilder
{
    public function __construct(
        private PayloadSchemaValidator|\Closure|null $payloadValidator = null,
        private JurisdictionFilter|\Closure|null $jurisdiction = null,
        private SettingsPort|\Closure|null $settings = null,
        private TenantContext|\Closure|null $tenant = null,
        private SchoolAttestationCountsReader|\Closure|null $attestation = null,
    ) {
        GovernmentAdmission::require('government.school.contingent_projection');
    }

    /** @param array<string, mixed> $payload */
    public function buildAnnual(
        string $schoolId,
        string $snapshotDate,
        ?DateTimeImmutable $submittedAt = null,
        ?string $ministryId = null,
        ?ContingentFormRevision $revision = null,
        array $payload = [],
    ): GovSchoolContingentSnapshot {
        GovernmentAdmission::require('government.school.contingent_projection');
        return $this->tenant->runForSchool(
            schoolId: $schoolId,
            operation: function () use ($schoolId, $snapshotDate, $submittedAt, $ministryId, $revision, $payload): GovSchoolContingentSnapshot {
                $snapshotModel = new GovSchoolContingentSnapshot;
                $existing = GovSchoolContingentSnapshot::query()
                    ->where(column: $snapshotModel->qualifyColumn('school_id'), operator: '=', value: $schoolId)
                    ->where(column: $snapshotModel->qualifyColumn('snapshot_date'), operator: '=', value: $snapshotDate)
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }

                $academicYear = AcademicYear::query()
                    ->where(column: 'school_id', operator: '=', value: $schoolId)
                    ->where(column: 'starts_on', operator: '<=', value: $snapshotDate)
                    ->where(column: 'ends_on', operator: '>=', value: $snapshotDate)
                    ->firstOrFail();

                $resolvedRevision = $revision ?? ContingentFormRevision::currentForAcademicYear(yearName: $academicYear->name);

                $jurisdictionMinistry = $this->resolveMinistryId(schoolId: $schoolId, date: $snapshotDate);
                if ($ministryId !== null && $ministryId !== $jurisdictionMinistry) {
                    throw new \LogicException('Snapshot ministry is outside the school jurisdiction.');
                }
                $ministryId = $jurisdictionMinistry;
                if ($ministryId === null) {
                    throw new \LogicException('School has no ministry jurisdiction on snapshot date.');
                }

                $yearStart = $academicYear->starts_on->toDateString();
                $counts = $this->aggregateCounts(schoolId: $schoolId, snapshotDate: $snapshotDate, yearStart: $yearStart);
                $reportCounts = $this->reportCounts(schoolId: $schoolId, academicYearId: $academicYear->id, snapshotDate: $snapshotDate, yearStart: $yearStart);
                $validatedPayload = $this->payloadValidator->assertValid(payload: $payload);
                $rolloutDate = $this->platformString(key: 'gov.contingent_wave_rollout_date');
                $isBackfill = $snapshotDate < $rolloutDate;

                return GovSchoolContingentSnapshot::query()->create([
                    ...$reportCounts,
                    'school_id' => $schoolId,
                    'ministry_id' => $ministryId,
                    'academic_year_id' => $academicYear->id,
                    'form_regulation_ref' => $resolvedRevision->formRegulationRef,
                    'form_okud' => $resolvedRevision->formOkud,
                    'reporting_year_label' => $resolvedRevision->reportingYearLabel,
                    'snapshot_date' => $snapshotDate,
                    'students_total' => $counts['students_total'],
                    'students_by_grade' => $counts['students_by_grade'],
                    'admissions_count' => $counts['admissions_count'],
                    'withdrawals_count' => $counts['withdrawals_count'],
                    'graduates_count' => $counts['graduates_count'],
                    'staff_total' => $counts['staff_total'],
                    'payload' => $validatedPayload,
                    'payload_schema_version' => $this->payloadValidator->schemaVersion(),
                    'submitted_at' => $submittedAt,
                    'is_backfill' => $isBackfill,
                ]);
            },
        );
    }

    /**
     * @return array{
     *     students_total: int,
     *     students_by_grade: array<string, int>,
     *     admissions_count: int,
     *     withdrawals_count: int,
     *     graduates_count: int,
     *     staff_total: int
     * }
     */
    private function aggregateCounts(string $schoolId, string $snapshotDate, string $yearStart): array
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

        $staffTotal = $this->staffAt(schoolId: $schoolId, snapshotDate: $snapshotDate)->count();

        return [
            'students_total' => $studentsTotal,
            'students_by_grade' => $studentsByGrade,
            'admissions_count' => $admissionsCount,
            'withdrawals_count' => $withdrawalsCount,
            'graduates_count' => $graduatesCount,
            'staff_total' => $staffTotal,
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

    /** @return array{gia_participants_count: int, gia_passed_count: int, certificates_issued_count: int, certificates_with_honors_count: int, staff_by_category: array<string, array<string, int>>} */
    private function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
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

        return [...$this->attestation->counts(schoolId: $schoolId, academicYearId: $academicYearId, yearStart: $yearStart, snapshotDate: $snapshotDate),
            'certificates_issued_count' => (clone $certificates)->count(),
            'certificates_with_honors_count' => $certificates->where('with_honors', true)->count(),
            'staff_by_category' => $staff,
        ];
    }

    private function resolveMinistryId(string $schoolId, string $date): ?string
    {
        $pairs = $this->jurisdiction->jurisdictionPairsForSchoolOn(schoolId: $schoolId, date: $date);

        return $pairs[0]['ministry_id'] ?? null;
    }

    private function platformString(string $key): string
    {
        $value = $this->tenant->runPlatform(
            fn (): mixed => $this->settings->resolve(key: $key),
        );
        if (! is_string($value) || $value === '') {
            throw new \LogicException("Setting {$key} must be a non-empty string.");
        }

        return $value;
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
