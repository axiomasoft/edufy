<?php

declare(strict_types=1);

namespace Government\Domain\Reporting\Services;

use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Domain\Models\GovAnnualStaging;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Reporting\AnnualReportProof;
use Government\Domain\Reporting\ContingentFormRevision;
use Government\Domain\Reporting\Schema\PayloadSchemaValidator;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Illuminate\Support\Facades\DB;

final readonly class ContingentSnapshotBuilder
{
    public function __construct(
        private PayloadSchemaValidator|\Closure|null $payloadValidator = null,
        private JurisdictionFilter|\Closure|null $jurisdiction = null,
        private SettingsPort|\Closure|null $settings = null,
        private TenantContext|\Closure|null $tenant = null,
        private GovernmentSchoolFacts|\Closure|null $schoolFacts = null,
    ) {
        RuntimeOwnerAdmission::requireFor('government.school.contingent_projection', null);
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
        throw new \LogicException('Annual official persistence requires a reconciled generation; use annual dispatch/worker.');
    }

    /** Diagnostic preparation only. It grants no complete-source qualification or official persistence. */
    public function prepareAnnual(
        string $schoolId,
        string $snapshotDate,
        ?DateTimeImmutable $submittedAt = null,
        ?string $ministryId = null,
        ?ContingentFormRevision $revision = null,
        array $payload = [],
    ): GovSchoolContingentSnapshot {
        RuntimeOwnerAdmission::requireFor('government.school.contingent_projection', null);

        return $this->tenant()->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $snapshotDate, $submittedAt, $ministryId, $revision, $payload): GovSchoolContingentSnapshot {
            if (DB::transactionLevel() !== 0) {
                throw new \LogicException('Annual source collection must run outside a SQL transaction.');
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
            $contingent = $this->facts()->contingentCountsWithMeta(schoolId: $schoolId, snapshotDate: $snapshotDate, yearStart: $yearStart);
            $report = $this->facts()->reportCountsWithMeta(schoolId: $schoolId, academicYearId: $academicYear['id'], snapshotDate: $snapshotDate, yearStart: $yearStart);
            $counts = $contingent['facts'];
            $reportCounts = $report['facts'];
            // The snapshot is only as complete as its weakest school source; nothing is reconstructed by assumption.
            $rank = ['complete' => 2, 'partial' => 1, 'missing' => 0];
            foreach ([$contingent, $report] as $source) {
                if (! isset($rank[$source['meta']['completeness'] ?? ''])) {
                    throw new \UnexpectedValueException('Annual source completeness is unknown.');
                }
            }
            $completeness = $rank[$contingent['meta']['completeness']] <= $rank[$report['meta']['completeness']]
                ? $contingent['meta']['completeness'] : $report['meta']['completeness'];
            $validatedPayload = $this->payloadValidator()->assertValid(payload: $payload);
            $rolloutDate = $this->platformString(key: 'gov.contingent_wave_rollout_date');
            $isBackfill = $snapshotDate < $rolloutDate;

            return new GovSchoolContingentSnapshot([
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
                'payload_schema_version' => $this->payloadValidator()->schemaVersion(),
                'submitted_at' => $submittedAt,
                'is_backfill' => $isBackfill,
                'completeness' => $completeness,
                'source_provenance' => ['contingent_counts' => $contingent['meta'], 'report_counts' => $report['meta']],
            ]);
        });
    }

    /** Local SQL only. The unique school/date key arbitrates concurrent builders without changing the first row. */
    public function storePreparedAnnual(GovSchoolContingentSnapshot $snapshot, ?string $generationId = null): GovSchoolContingentSnapshot
    {
        RuntimeOwnerAdmission::requireFor('government.school.contingent_projection', null);
        if ($generationId === null || DB::transactionLevel() === 0) {
            throw new \LogicException('Annual official persistence requires fenced reconciled staging.');
        }

        return $this->tenant()->runFor(new TenantKey('school', $snapshot->school_id), function () use ($snapshot, $generationId): GovSchoolContingentSnapshot {
            $stage = GovAnnualStaging::query()->from('gov_annual_staging as s')->join('gov_annual_runs as r', 'r.generation_id', '=', 's.generation_id')
                ->where('s.generation_id', $generationId)->where('s.school_id', $snapshot->school_id)
                ->where('r.phase', 'official')->whereNotNull('r.receipt')->first(['s.basis_digest']);
            $digest = AnnualReportProof::digest(AnnualReportProof::basis($snapshot));
            if ($stage === null || $stage->basis_digest !== $digest) {
                throw new \LogicException('Annual official persistence has no exact reconciled basis.');
            }

            $stored = GovSchoolContingentSnapshot::query()->where($snapshot->qualifyColumn('school_id'), $snapshot->school_id)->firstOrCreate(
                ['school_id' => $snapshot->school_id, 'snapshot_date' => $snapshot->snapshot_date->toDateString()],
                $snapshot->attributesToArray(),
            );
            if (AnnualReportProof::digest(AnnualReportProof::basis($stored)) !== $digest) {
                throw new \LogicException('official_basis_conflict: retain first official values/submission and block annual publication.');
            }

            return $stored;
        });
    }

    private function resolveMinistryId(string $schoolId, string $date): ?string
    {
        $pairs = $this->jurisdiction()->jurisdictionPairsForSchoolOn(schoolId: $schoolId, date: $date);

        return $pairs[0]['ministry_id'] ?? null;
    }

    private function platformString(string $key): string
    {
        $value = $this->tenant()->runFor(TenantKey::platform(),
            fn (): mixed => $this->settings()->resolve(key: $key),
        );
        if (! is_string($value) || $value === '') {
            throw new \LogicException("Setting {$key} must be a non-empty string.");
        }

        return $value;
    }

    private function tenant(): TenantContext
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class);
    }

    private function payloadValidator(): PayloadSchemaValidator
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->payloadValidator, PayloadSchemaValidator::class);
    }

    private function jurisdiction(): JurisdictionFilter
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->jurisdiction, JurisdictionFilter::class);
    }

    private function settings(): SettingsPort
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class);
    }

    private function facts(): GovernmentSchoolFacts
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->schoolFacts, GovernmentSchoolFacts::class);
    }
}
