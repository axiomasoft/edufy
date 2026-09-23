<?php

declare(strict_types=1);

namespace Government\Domain\Reporting\Services;

use Contingent\Domain\Enums\EnrollmentEntryBasis;
use Contingent\Domain\Enums\EnrollmentExitBasis;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use DateTimeImmutable;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Reporting\ContingentFormRevision;
use Government\Domain\Reporting\Schema\PayloadSchemaValidator;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class ContingentSnapshotBuilder
{
    public function __construct(
        private PayloadSchemaValidator $payloadValidator,
        private JurisdictionFilter $jurisdiction,
        private SettingsPort $settings,
        private TenantContext $tenant,
    ) {}

    /** @param array<string, mixed> $payload */
    public function buildAnnual(
        string $schoolId,
        string $snapshotDate,
        ?DateTimeImmutable $submittedAt = null,
        ?string $ministryId = null,
        ?ContingentFormRevision $revision = null,
        array $payload = [],
    ): GovSchoolContingentSnapshot {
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

                $ministryId ??= $this->resolveMinistryId(schoolId: $schoolId, date: $snapshotDate);
                if ($ministryId === null) {
                    throw new \LogicException('School has no ministry jurisdiction on snapshot date.');
                }

                $yearStart = $academicYear->starts_on->toDateString();
                $counts = $this->aggregateCounts(schoolId: $schoolId, snapshotDate: $snapshotDate, yearStart: $yearStart);
                $validatedPayload = $this->payloadValidator->assertValid(payload: $payload);
                $rolloutDate = $this->platformString(key: 'gov.contingent_wave_rollout_date');
                $isBackfill = $snapshotDate < $rolloutDate;

                return GovSchoolContingentSnapshot::query()->create([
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
            $classIds = StudentEnrollment::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->whereIn('student_id', $studentIds)
                ->where(column: 'is_active', operator: '=', value: true)
                ->where(column: 'enrolled_at', operator: '<=', value: $snapshotDate)
                ->pluck('class_id')
                ->unique()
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

        $staffTotal = SchoolStaff::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'is_active', operator: '=', value: true)
            ->whereNull('fired_at')
            ->count()
            + SchoolStaff::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'is_active', operator: '=', value: true)
                ->where(column: 'fired_at', operator: '>', value: $snapshotDate)
                ->count();

        return [
            'students_total' => $studentsTotal,
            'students_by_grade' => $studentsByGrade,
            'admissions_count' => $admissionsCount,
            'withdrawals_count' => $withdrawalsCount,
            'graduates_count' => $graduatesCount,
            'staff_total' => $staffTotal,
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
