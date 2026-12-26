<?php

declare(strict_types=1);

namespace Government\Domain\Reporting;

use Government\Domain\Ministry\ValueObjects\JurisdictionAuthorityCut;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Reporting\Schema\PayloadSchemaValidator;
use Illuminate\Support\Facades\DB;
use LogicException;
use Opis\JsonSchema\Validator;

/**
 * Multi-page Source Sessions v2 consumer implementation of AnnualReportSource (H03 / M4-M9).
 * Executes open -> page(initial) -> seal -> page(changes/final catch-up) -> reconcile -> release
 * outside SQL transactions, intersecting School historical roster at H1 with Government dated jurisdiction at J0.
 */
final class GovernmentAnnualReportSource implements AnnualReportSource
{
    /** @var array<string, array<string, GovSchoolContingentSnapshot>> */
    private array $stagedSnapshotsBySession = [];

    /** @var array<string, array<string, mixed>> */
    private array $manifestsByGeneration = [];

    public function __construct(
        private readonly GovernmentReportingSourceSessionPort $sessions,
        private readonly ?PayloadSchemaValidator $payloadValidator = null,
        private readonly int $pageLimit = 100,
    ) {
        if ($this->pageLimit < 1 || $this->pageLimit > 128) {
            throw new \InvalidArgumentException('Source session pageLimit must be between 1 and 128.');
        }
    }

    public function manifest(GovProjectionGeneration $generation, JurisdictionAuthorityCut $authority, array $jurisdictions): array
    {
        $this->assertOutsideTransaction();
        if (isset($this->manifestsByGeneration[$generation->id])) {
            return $this->manifestsByGeneration[$generation->id];
        }

        $snapshotDate = $generation->window_from->toDateString();
        $requestKey = (string) ($generation->annual_request_key ?? $generation->id);
        $selection = [
            'kind' => 'annual',
            'from' => $snapshotDate,
            'to' => $snapshotDate,
            'school_id' => null,
            'form_version' => '483/2025-09-16',
            'algorithm_version' => 'oo1-483-v2',
            'min_cell' => 1,
        ];

        $opened = $this->sessions->open('open:'.$requestKey, $generation->id, $selection);
        $sessionId = (string) $opened['session_id'];
        $initialCutId = (string) $opened['initial_cut']['cut_id'];
        $h0Cursor = (string) $opened['initial_cut']['cursor'];

        $initialRoster = $this->drainStream($sessionId, $initialCutId, 'roster');
        $initialCoverage = $this->drainStream($sessionId, $initialCutId, 'coverage');
        $initialAggregates = $this->drainStream($sessionId, $initialCutId, 'aggregates');

        $sealed = $this->sessions->seal($sessionId, 'seal:'.$requestKey);
        $finalCut = $sealed['final_cut'];
        $finalCutId = (string) $finalCut['cut_id'];
        $h1Cursor = (string) $finalCut['cursor'];

        $changes = $this->drainStream($sessionId, $finalCutId, 'changes');
        if ($changes !== [] || $h0Cursor !== $h1Cursor) {
            // Re-scan on final_cut to catch up any school inserted before the initial page cursor, updated, or deleted in (H0, H1].
            $finalRoster = $this->drainStream($sessionId, $finalCutId, 'roster');
            $finalCoverage = $this->drainStream($sessionId, $finalCutId, 'coverage');
            $finalAggregates = $this->drainStream($sessionId, $finalCutId, 'aggregates');
        } else {
            $finalRoster = $initialRoster;
            $finalCoverage = $initialCoverage;
            $finalAggregates = $initialAggregates;
        }

        $consumerRosterDigest = AnnualReportProof::digest($finalRoster);
        $consumerCoverageDigest = AnnualReportProof::digest($finalCoverage);
        $consumerAggregateDigest = AnnualReportProof::digest($finalAggregates);
        $consumerCounts = $this->computeCounts($finalRoster, $finalCoverage, $finalAggregates, $changes);

        if ($consumerRosterDigest !== ($sealed['roster_digest'] ?? null)
            || $consumerCoverageDigest !== ($sealed['coverage_digest'] ?? null)
            || $consumerAggregateDigest !== ($sealed['aggregate_digest'] ?? null)
            || AnnualReportProof::canonical($consumerCounts) !== AnnualReportProof::canonical($sealed['counts'] ?? [])) {
            throw new LogicException('digest_mismatch: consumer paged final cut digests do not match producer sealed cut.');
        }

        $rosterBySchool = [];
        foreach ($finalRoster as $row) {
            if (($row['is_active'] ?? true) === true) {
                $rosterBySchool[(string) $row['school_id']] = $row;
            }
        }
        $coverageBySchool = [];
        foreach ($finalCoverage as $row) {
            $coverageBySchool[(string) $row['school_id']] = $row;
        }
        $aggregateBySchool = [];
        foreach ($finalAggregates as $row) {
            $aggregateBySchool[(string) $row['school_id']] = $row;
        }

        $excludedWithoutJurisdiction = array_values(array_diff(array_keys($rosterBySchool), array_keys($jurisdictions)));
        sort($excludedWithoutJurisdiction, SORT_STRING);

        ksort($jurisdictions, SORT_STRING);
        $datasets = ['academic_year', 'contingent_counts', 'report_counts', 'gia'];
        $snapshots = [];
        $hash = hash_init('sha256');

        foreach ($jurisdictions as $schoolId => $ministryId) {
            if (! isset($rosterBySchool[$schoolId])) {
                throw new LogicException("roster_mismatch: school {$schoolId} in Government jurisdiction is absent from School roster at final cut.");
            }
        }

        foreach ($jurisdictions as $schoolId => $ministryId) {
            $schoolCoverage = $coverageBySchool[$schoolId] ?? null;
            $schoolAggregate = $aggregateBySchool[$schoolId] ?? null;
            if ($schoolCoverage === null || $schoolAggregate === null || ($schoolCoverage['completeness'] ?? null) !== 'complete') {
                $gaps = implode(',', $schoolCoverage['gaps'] ?? ['missing_coverage']);
                throw new LogicException("coverage_gap: school {$schoolId} is not complete at final cut ({$gaps}).");
            }
            foreach ($datasets as $dataset) {
                if (($schoolCoverage['datasets'][$dataset]['completeness'] ?? null) !== 'complete') {
                    throw new LogicException("coverage_gap: school {$schoolId} dataset {$dataset} is not complete at final cut.");
                }
            }

            $snapshot = $this->buildSnapshotRow(
                schoolId: $schoolId,
                ministryId: $ministryId,
                snapshotDate: $snapshotDate,
                sourceEpoch: (string) $finalCut['epoch'],
                finalCursor: $h1Cursor,
                registrationHash: (string) $sealed['registration_hash'],
                coverageDigest: $consumerCoverageDigest,
                datasets: $datasets,
                coverage: $schoolCoverage,
                aggregate: $schoolAggregate,
                synthetic: (bool) ($sealed['synthetic'] ?? false),
            );
            $snapshots[$schoolId] = $snapshot;
            hash_update($hash, AnnualReportProof::canonical([
                'school_id' => $schoolId,
                'basis_digest' => AnnualReportProof::digest(AnnualReportProof::basis($snapshot)),
            ])."\n");
        }

        $manifest = [
            'protocol' => 'government_reporting_source/1',
            'consumer' => 'government',
            'purpose' => 'government.reporting.capture',
            'synthetic' => (bool) ($sealed['synthetic'] ?? false),
            'generation_id' => $generation->id,
            'snapshot_date' => $snapshotDate,
            'session_id' => $sessionId,
            'source_epoch' => (string) $finalCut['epoch'],
            'cut_id' => $finalCutId,
            'initial_cursor' => $h0Cursor,
            'final_cursor' => $h1Cursor,
            'scan_through_cursor' => (string) $finalCut['scan_through_cursor'],
            'authority' => ['epoch' => $authority->epoch, 'cursor' => $authority->cursor],
            'authority_digest' => AnnualReportProof::digest($jurisdictions),
            'scope_count' => count($jurisdictions),
            'excluded_without_jurisdiction_school_ids' => $excludedWithoutJurisdiction,
            'coverage' => 'complete',
            'roster' => 'complete',
            'authority_reconciliation' => 'complete',
            'datasets' => $datasets,
            'selection_hash' => (string) $sealed['selection_hash'],
            'registration_hash' => (string) $sealed['registration_hash'],
            'roster_digest' => $consumerRosterDigest,
            'aggregate_digest' => $consumerAggregateDigest,
            'coverage_digest' => $consumerCoverageDigest,
            'consumer_counts' => $consumerCounts,
            'output_digest' => 'sha256:'.hash_final($hash),
            'status' => 'sealed',
        ];

        AnnualReportProof::manifest($manifest, $generation, $authority, $jurisdictions);
        $this->stagedSnapshotsBySession[$sessionId] = $snapshots;
        $this->manifestsByGeneration[$generation->id] = $manifest;

        return $manifest;
    }

    public function snapshot(array $manifest, string $schoolId): GovSchoolContingentSnapshot
    {
        $this->assertOutsideTransaction();
        $this->assertCurrent($manifest);
        $sessionId = (string) $manifest['session_id'];

        if (isset($this->stagedSnapshotsBySession[$sessionId][$schoolId])) {
            return clone $this->stagedSnapshotsBySession[$sessionId][$schoolId];
        }

        $cutId = (string) $manifest['cut_id'];
        $coveragePage = $this->sessions->page($sessionId, $cutId, 'coverage', $schoolId, null, 1);
        $aggregatePage = $this->sessions->page($sessionId, $cutId, 'aggregates', $schoolId, null, 1);
        $schoolCoverage = $coveragePage['rows'][0] ?? null;
        $schoolAggregate = $aggregatePage['rows'][0] ?? null;
        if ($schoolCoverage === null || $schoolAggregate === null) {
            throw new LogicException("School {$schoolId} is missing from sealed source session {$sessionId}.");
        }

        $ministryId = (string) DB::table('org_school_ministry_history')
            ->where('school_id', $schoolId)
            ->where('valid_from', '<=', $manifest['snapshot_date'])
            ->where(DB::raw("COALESCE(valid_to, 'infinity'::date)"), '>', $manifest['snapshot_date'])
            ->value('ministry_id');

        $row = $this->buildSnapshotRow(
            schoolId: $schoolId,
            ministryId: $ministryId,
            snapshotDate: (string) $manifest['snapshot_date'],
            sourceEpoch: (string) $manifest['source_epoch'],
            finalCursor: (string) $manifest['final_cursor'],
            registrationHash: (string) $manifest['registration_hash'],
            coverageDigest: (string) $manifest['coverage_digest'],
            datasets: $manifest['datasets'],
            coverage: $schoolCoverage,
            aggregate: $schoolAggregate,
            synthetic: (bool) ($manifest['synthetic'] ?? false),
        );
        $this->stagedSnapshotsBySession[$sessionId][$schoolId] = $row;

        return clone $row;
    }

    public function reconcile(array $manifest, string $outputDigest, int $count): array
    {
        $this->assertOutsideTransaction();
        $sessionId = (string) $manifest['session_id'];
        $cutId = (string) $manifest['cut_id'];

        $producerReconciliation = $this->sessions->reconcile(
            sessionId: $sessionId,
            cutId: $cutId,
            consumerRosterDigest: (string) $manifest['roster_digest'],
            consumerAggregateDigest: (string) $manifest['aggregate_digest'],
            consumerCoverageDigest: (string) $manifest['coverage_digest'],
            consumerCounts: $manifest['consumer_counts'] ?? [],
        );

        if (($producerReconciliation['verdict'] ?? null) !== 'match'
            || ($producerReconciliation['receipt_status'] ?? null) !== 'valid'
            || ! is_array($producerReconciliation['receipt'] ?? null)) {
            $reason = (string) ($producerReconciliation['reason'] ?? $producerReconciliation['verdict'] ?? 'reconciliation_failed');
            throw new LogicException("Annual source session reconciliation failed: {$reason}.");
        }

        $expected = $manifest;
        unset($expected['status']);

        $receipt = [
            'manifest_digest' => AnnualReportProof::digest($expected),
            'session_id' => $sessionId,
            'generation_id' => (string) $manifest['generation_id'],
            'output_digest' => $outputDigest,
            'scope_count' => $count,
            'verdict' => 'match',
            'receipt_status' => 'valid',
            'producer_receipt_digest' => (string) ($producerReconciliation['receipt']['receipt_digest'] ?? ''),
            'synthetic' => (bool) ($manifest['synthetic'] ?? false),
        ];

        AnnualReportProof::receipt($receipt, $manifest, $outputDigest, $count);

        return $receipt;
    }

    public function assertCurrent(array $manifest): void
    {
        $this->assertOutsideTransaction();
        $sessionId = (string) ($manifest['session_id'] ?? '');
        if ($sessionId === '') {
            throw new LogicException('Annual source manifest has no session_id.');
        }

        $status = $this->sessions->status($sessionId);
        if (! in_array($status['status'] ?? null, ['sealed', 'released'], true)
            || ($status['receipt_status'] ?? null) === 'revoked'
            || ($status['final_cut']['epoch'] ?? null) !== ($manifest['source_epoch'] ?? null)
            || ($status['final_cut']['cursor'] ?? null) !== ($manifest['final_cursor'] ?? null)) {
            throw new LogicException('Annual source session or receipt is revoked or unavailable.');
        }
    }

    public function release(array $manifest, array $receipt): void
    {
        $this->assertOutsideTransaction();
        $sessionId = (string) $manifest['session_id'];
        $generationId = (string) $manifest['generation_id'];
        $producerReceiptDigest = isset($receipt['producer_receipt_digest']) && $receipt['producer_receipt_digest'] !== ''
            ? (string) $receipt['producer_receipt_digest']
            : null;

        $this->sessions->release($sessionId, 'release:'.$generationId, $producerReceiptDigest);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function drainStream(string $sessionId, string $cutId, string $stream, ?string $schoolId = null): array
    {
        $rows = [];
        $cursor = null;
        do {
            $page = $this->sessions->page($sessionId, $cutId, $stream, $schoolId, $cursor, $this->pageLimit);
            foreach ($page['rows'] as $row) {
                $rows[] = $row;
            }
            $cursor = $page['next_cursor'];
            $hasMore = $page['has_more'];
        } while ($hasMore);

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $roster
     * @param  list<array<string, mixed>>  $coverage
     * @param  list<array<string, mixed>>  $aggregates
     * @param  list<array<string, mixed>>  $changes
     * @return array<string, int>
     */
    private function computeCounts(array $roster, array $coverage, array $aggregates, array $changes): array
    {
        $complete = 0;
        $partial = 0;
        $missing = 0;
        $unknownBefore = 0;
        foreach ($coverage as $row) {
            match ($row['completeness'] ?? 'missing') {
                'complete' => $complete++,
                'partial' => $partial++,
                'unknown_before' => $unknownBefore++,
                default => $missing++,
            };
        }

        return [
            'roster_count' => count($roster),
            'coverage_count' => count($coverage),
            'aggregate_count' => count($aggregates),
            'change_count' => count($changes),
            'complete_count' => $complete,
            'partial_count' => $partial,
            'missing_count' => $missing,
            'unknown_before_count' => $unknownBefore,
        ];
    }

    /**
     * @param  list<string>  $datasets
     * @param  array<string, mixed>  $coverage
     * @param  array<string, mixed>  $aggregate
     */
    private function buildSnapshotRow(
        string $schoolId,
        string $ministryId,
        string $snapshotDate,
        string $sourceEpoch,
        string $finalCursor,
        string $registrationHash,
        string $coverageDigest,
        array $datasets,
        array $coverage,
        array $aggregate,
        bool $synthetic,
    ): GovSchoolContingentSnapshot {
        $facts = $aggregate['facts'] ?? [];
        $academicYear = $facts['academic_year'] ?? null;
        if (! is_array($academicYear) || ! isset($academicYear['id'], $academicYear['name'])) {
            throw new LogicException("School {$schoolId} lacks academic year facts on {$snapshotDate}.");
        }
        $contingent = $facts['contingent_counts'] ?? [];
        $report = $facts['report_counts'] ?? [];
        $revision = ContingentFormRevision::currentForAcademicYear((string) $academicYear['name']);
        $validator = $this->payloadValidator ?? (DB::getFacadeApplication()?->bound(PayloadSchemaValidator::class) === true
            ? app(PayloadSchemaValidator::class)
            : PayloadSchemaValidator::fromSchemaJson(
                (string) file_get_contents(dirname((string) (new \ReflectionClass(PayloadSchemaValidator::class))->getFileName()).'/contingent_payload.schema.json'),
                new Validator,
            ));
        $validatedPayload = $validator->assertValid([]);

        $completeness = (string) ($coverage['completeness'] ?? 'missing');
        $contingentCompleteness = (string) ($coverage['datasets']['contingent_counts']['completeness'] ?? $completeness);
        $reportCompleteness = (string) ($coverage['datasets']['report_counts']['completeness'] ?? $completeness);

        return (new GovSchoolContingentSnapshot)->setDateFormat('Y-m-d H:i:s')->fill([
            'school_id' => $schoolId,
            'ministry_id' => $ministryId,
            'academic_year_id' => (string) $academicYear['id'],
            'snapshot_date' => $snapshotDate,
            'form_regulation_ref' => $revision->formRegulationRef,
            'form_okud' => $revision->formOkud,
            'reporting_year_label' => $revision->reportingYearLabel,
            'students_total' => (int) ($contingent['students_total'] ?? 0),
            'students_by_grade' => (array) ($contingent['students_by_grade'] ?? []),
            'admissions_count' => (int) ($contingent['admissions_count'] ?? 0),
            'withdrawals_count' => (int) ($contingent['withdrawals_count'] ?? 0),
            'graduates_count' => (int) ($contingent['graduates_count'] ?? 0),
            'staff_total' => (int) ($contingent['staff_total'] ?? 0),
            'gia_participants_count' => (int) ($report['gia_participants_count'] ?? 0),
            'gia_passed_count' => (int) ($report['gia_passed_count'] ?? 0),
            'certificates_issued_count' => (int) ($report['certificates_issued_count'] ?? 0),
            'certificates_with_honors_count' => (int) ($report['certificates_with_honors_count'] ?? 0),
            'staff_by_category' => (array) ($report['staff_by_category'] ?? []),
            'payload' => $validatedPayload,
            'payload_schema_version' => $validator->schemaVersion(),
            'submitted_at' => $snapshotDate.'T12:00:00Z',
            'is_backfill' => false,
            'completeness' => $completeness,
            'source_provenance' => [
                'contingent_counts' => [
                    'completeness' => $contingentCompleteness,
                    'revision' => 'cursor:'.$finalCursor,
                ],
                'report_counts' => [
                    'completeness' => $reportCompleteness,
                    'revision' => 'cursor:'.$finalCursor,
                ],
                'annual_basis' => [
                    'synthetic' => $synthetic,
                    'source_epoch' => $sourceEpoch,
                    'source_cursor' => $finalCursor,
                    'registration_hash' => $registrationHash,
                    'coverage_digest' => $coverageDigest,
                    'datasets' => $datasets,
                    'completeness' => $completeness,
                ],
            ],
        ]);
    }

    private function assertOutsideTransaction(): void
    {
        if (DB::getFacadeApplication()?->bound('db') === true && DB::transactionLevel() !== 0) {
            throw new LogicException('GovernmentAnnualReportSource operations must run outside a SQL transaction.');
        }
    }
}
