<?php

declare(strict_types=1);

namespace Government\Domain\Reporting\Services;

use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Application\Ports\School\SchoolAttestationCountsReader;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Reporting\ContingentFormRevision;
use Government\Domain\Reporting\Schema\PayloadSchemaValidator;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Government\Infrastructure\Composition\GovernmentAdmission;

final readonly class ContingentSnapshotBuilder
{
    public function __construct(
        private PayloadSchemaValidator|\Closure|null $payloadValidator = null,
        private JurisdictionFilter|\Closure|null $jurisdiction = null,
        private SettingsPort|\Closure|null $settings = null,
        private TenantContext|\Closure|null $tenant = null,
        private SchoolAttestationCountsReader|\Closure|null $attestation = null,
        private GovernmentSchoolFacts|\Closure|null $schoolFacts = null,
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

                $academicYear = $this->facts()->academicYearOn(schoolId: $schoolId, date: $snapshotDate)
                    ?? throw new \LogicException('No academic year covers the snapshot date.');

                $resolvedRevision = $revision ?? ContingentFormRevision::currentForAcademicYear(yearName: $academicYear['name']);

                $jurisdictionMinistry = $this->resolveMinistryId(schoolId: $schoolId, date: $snapshotDate);
                if ($ministryId !== null && $ministryId !== $jurisdictionMinistry) {
                    throw new \LogicException('Snapshot ministry is outside the school jurisdiction.');
                }
                $ministryId = $jurisdictionMinistry;
                if ($ministryId === null) {
                    throw new \LogicException('School has no ministry jurisdiction on snapshot date.');
                }

                $yearStart = $academicYear['starts_on'];
                $counts = $this->facts()->contingentCounts(schoolId: $schoolId, snapshotDate: $snapshotDate, yearStart: $yearStart);
                $reportCounts = $this->reportCounts(schoolId: $schoolId, academicYearId: $academicYear['id'], snapshotDate: $snapshotDate, yearStart: $yearStart);
                $validatedPayload = $this->payloadValidator->assertValid(payload: $payload);
                $rolloutDate = $this->platformString(key: 'gov.contingent_wave_rollout_date');
                $isBackfill = $snapshotDate < $rolloutDate;

                return GovSchoolContingentSnapshot::query()->create([
                    ...$reportCounts,
                    'school_id' => $schoolId,
                    'ministry_id' => $ministryId,
                    'academic_year_id' => $academicYear['id'],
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

    /** @return array{gia_participants_count: int, gia_passed_count: int, certificates_issued_count: int, certificates_with_honors_count: int, staff_by_category: array<string, array<string, int>>} */
    private function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        return [...$this->attestation->counts(schoolId: $schoolId, academicYearId: $academicYearId, yearStart: $yearStart, snapshotDate: $snapshotDate),
            ...$this->facts()->reportCounts(schoolId: $schoolId, academicYearId: $academicYearId, snapshotDate: $snapshotDate, yearStart: $yearStart),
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

    private function facts(): GovernmentSchoolFacts
    {
        return GovernmentAdmission::resolve($this->schoolFacts, GovernmentSchoolFacts::class);
    }
}
