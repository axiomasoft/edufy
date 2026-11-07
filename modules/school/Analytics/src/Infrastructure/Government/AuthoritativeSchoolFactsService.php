<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Government;

use Analytics\Contracts\AuthoritativeSchoolFacts;
use Analytics\Contracts\AuthoritativeSchoolFactsAuthority;
use Analytics\Contracts\GovernmentSchoolFacts;
use Analytics\Domain\Government\CellSuppression;
use Carbon\CarbonImmutable;
use Contingent\Contracts\ContingentReportingCaptureChangesReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Journal\Contracts\JournalReportingCaptureChangesReader;
use Journal\Contracts\SchoolAttestationCountsReader;
use LogicException;
use OverflowException;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\ReportingCaptureCut;
use SchoolOrg\Contracts\SchoolReportingCaptureChangesReader;

final class AuthoritativeSchoolFactsService implements AuthoritativeSchoolFacts
{
    private const int MAX_PAGE_LIMIT = 128;

    private const int MAX_ROW_BYTES = 524288;

    public int $maxRowBytes = self::MAX_ROW_BYTES;

    /** @var array<string, array<string, mixed>> */
    private array $sessions = [];

    /** @var array<string, string> */
    private array $openRequests = [];

    /**
     * @var array<string, list<string>>
     */
    private const array DATASET_CAPTURE_DEPENDENCIES = [
        'academic_year' => ['school', 'academic_year', 'class'],
        'contingent_counts' => ['school', 'academic_year', 'class', 'school_enrollment', 'student_enrollment', 'staff'],
        'report_counts' => ['school', 'academic_year', 'class', 'staff', 'education_document', 'gia_admission', 'gia_result'],
        'gia' => ['school', 'academic_year', 'class', 'gia_admission', 'gia_result'],
        'daily_activity' => ['school', 'attendance', 'mark'],
    ];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ReportingCapture $capture,
        private readonly SchoolReportingCaptureChangesReader $schoolChanges,
        private readonly ContingentReportingCaptureChangesReader $contingentChanges,
        private readonly JournalReportingCaptureChangesReader $journalChanges,
        private readonly GovernmentSchoolFacts $facts,
        private readonly AuthoritativeSchoolFactsAuthority $authority,
        private readonly ?SchoolAttestationCountsReader $attestation = null,
    ) {}

    public function qualifySchoolPeriod(string $schoolId, string $kind, string $from, string $to, int $minCell = 5): array
    {
        $this->assertOutsideTransaction();
        if (! Str::isUuid($schoolId)) {
            throw new InvalidArgumentException('School ID must be a valid UUID.');
        }
        $selection = [
            'kind' => $kind,
            'from' => $from,
            'to' => $to,
            'school_id' => $schoolId,
            'form_version' => $kind === 'annual' ? '483/2025-09-16' : 'daily/v2',
            'algorithm_version' => $kind === 'annual' ? 'oo1-483-v2' : 'daily-v2',
            'min_cell' => $kind === 'annual' ? max(1, $minCell) : max(5, $minCell),
        ];
        $this->validateSelection($selection);
        $this->authority->assertConsumerAuthorized('government', 'government.reporting.source_session', $selection);

        $cut = $this->capture->capture();

        return $this->evaluateSchoolAtCut($schoolId, $selection, $cut);
    }

    public function open(string $consumer, string $requestKey, string $generationId, array $selection): array
    {
        $this->assertOutsideTransaction();
        $this->assertConsumerAndKey($consumer, $requestKey);
        if (! Str::isUuid($generationId)) {
            throw new InvalidArgumentException('Generation ID must be a valid UUID.');
        }
        $normalizedSelection = $this->normalizeSelection($selection);
        $this->validateSelection($normalizedSelection);
        $this->authority->assertConsumerAuthorized($consumer, 'government.reporting.source_session', $normalizedSelection);

        $selectionHash = self::digest($normalizedSelection);
        $idempotencyKey = $consumer.':'.$requestKey;
        if (isset($this->openRequests[$idempotencyKey])) {
            $existingSessionId = $this->openRequests[$idempotencyKey];
            $existing = $this->sessions[$existingSessionId];
            if ($existing['generation_id'] !== $generationId || $existing['selection_hash'] !== $selectionHash) {
                throw new InvalidArgumentException('idempotency_payload_mismatch: open request key reused with different selection or generation.');
            }

            return $this->openResponse($existing);
        }

        $h0 = $this->capture->capture();
        $sessionId = (string) Str::uuid7();
        $initialCutId = (string) Str::uuid7();
        $cutSnapshot = $this->collectCutSnapshot($normalizedSelection, $h0);

        $session = [
            'session_id' => $sessionId,
            'consumer' => $consumer,
            'open_request_key' => $requestKey,
            'seal_request_key' => null,
            'release_request_key' => null,
            'generation_id' => $generationId,
            'selection' => $normalizedSelection,
            'selection_hash' => $selectionHash,
            'registration_hash' => $this->authority->registrationHash(),
            'synthetic' => $this->authority->isSynthetic(),
            'status' => 'ready',
            'receipt_status' => 'unknown',
            'last_error' => null,
            'expires_at' => CarbonImmutable::now('UTC')->addMinutes(15)->toIso8601String(),
            'initial_cut' => [
                'cut_id' => $initialCutId,
                'epoch' => $h0->epoch,
                'cursor' => $h0->cursor,
                'scan_through_cursor' => $h0->cursor,
            ],
            'final_cut' => null,
            'cuts' => [
                $initialCutId => $cutSnapshot,
            ],
            'receipt' => null,
        ];

        $this->sessions[$sessionId] = $session;
        $this->openRequests[$idempotencyKey] = $sessionId;

        return $this->openResponse($session);
    }

    public function status(string $consumer, string $sessionId): array
    {
        $this->assertOutsideTransaction();
        $session = &$this->requireSession($consumer, $sessionId);
        $this->refreshRevocationState($session);

        return [
            'session_id' => $session['session_id'],
            'generation_id' => $session['generation_id'],
            'status' => $session['status'],
            'initial_cut' => $session['initial_cut'],
            'final_cut' => $session['final_cut'],
            'receipt_status' => $session['receipt_status'],
            'registration_hash' => $session['registration_hash'],
            'selection_hash' => $session['selection_hash'],
            'synthetic' => $session['synthetic'],
            'checked_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'last_error' => $session['last_error'],
        ];
    }

    public function page(
        string $consumer,
        string $sessionId,
        string $cutId,
        string $stream,
        ?string $schoolId = null,
        ?string $cursor = null,
        int $limit = 100,
    ): array {
        $this->assertOutsideTransaction();
        if ($limit < 1 || $limit > self::MAX_PAGE_LIMIT) {
            throw new InvalidArgumentException('page_limit_exceeded: limit must be between 1 and 128.');
        }
        if (! in_array($stream, ['roster', 'coverage', 'aggregates', 'changes'], true)) {
            throw new InvalidArgumentException('Unknown source session stream.');
        }
        if ($schoolId !== null && ! Str::isUuid($schoolId)) {
            throw new InvalidArgumentException('Invalid school_id filter.');
        }

        $session = &$this->requireSession($consumer, $sessionId);
        $this->refreshRevocationState($session);
        if (in_array($session['status'], ['revoked', 'released'], true)) {
            throw new LogicException('session_revoked: cannot page a revoked or released source session.');
        }
        if (! isset($session['cuts'][$cutId])) {
            throw new InvalidArgumentException('Unknown cut_id for this source session.');
        }
        if ($stream === 'changes' && ($session['final_cut']['cut_id'] ?? null) !== $cutId) {
            throw new InvalidArgumentException('Changes stream is only available on the sealed final cut.');
        }

        $offset = 0;
        if ($cursor !== null) {
            $offset = $this->decodeCursor(
                cursor: $cursor,
                sessionId: $sessionId,
                cutId: $cutId,
                stream: $stream,
                schoolId: $schoolId,
                selectionHash: $session['selection_hash'],
            );
        }

        /** @var list<array<string, mixed>> $allRows */
        $allRows = $session['cuts'][$cutId][$stream] ?? [];
        if ($schoolId !== null) {
            $allRows = array_values(array_filter($allRows, static function (array $row) use ($stream, $schoolId): bool {
                if ($stream === 'changes') {
                    return in_array($schoolId, $row['affected_school_ids'] ?? [], true);
                }

                return ($row['school_id'] ?? null) === $schoolId;
            }));
        }

        $slice = array_slice($allRows, $offset, $limit);
        foreach ($slice as $row) {
            $encoded = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (strlen($encoded) > $this->maxRowBytes) {
                throw new OverflowException('row_too_large: source session row exceeds 512 KiB.');
            }
        }

        $nextOffset = $offset + count($slice);
        $hasMore = $nextOffset < count($allRows);
        $nextCursor = $hasMore ? $this->encodeCursor(
            offset: $nextOffset,
            sessionId: $sessionId,
            cutId: $cutId,
            stream: $stream,
            schoolId: $schoolId,
            selectionHash: $session['selection_hash'],
        ) : null;

        return [
            'rows' => $slice,
            'next_cursor' => $nextCursor,
            'has_more' => $hasMore,
        ];
    }

    public function seal(string $consumer, string $sessionId, string $requestKey): array
    {
        $this->assertOutsideTransaction();
        $this->assertConsumerAndKey($consumer, $requestKey);
        $session = &$this->requireSession($consumer, $sessionId);
        $this->refreshRevocationState($session);

        if ($session['status'] === 'revoked' || $session['status'] === 'released') {
            throw new LogicException('session_revoked: cannot seal a revoked or released source session.');
        }
        if ($session['status'] === 'sealed') {
            if ($session['seal_request_key'] !== $requestKey) {
                throw new InvalidArgumentException('idempotency_payload_mismatch: seal request key conflicts with already sealed session.');
            }

            return $this->sealResponse($session);
        }

        $h0 = new ReportingCaptureCut($session['initial_cut']['epoch'], $session['initial_cut']['cursor']);
        $h1 = $this->capture->capture();
        if ($h1->epoch !== $h0->epoch
            || strlen($h1->cursor) < strlen($h0->cursor)
            || (strlen($h1->cursor) === strlen($h0->cursor) && strcmp($h1->cursor, $h0->cursor) < 0)) {
            $session['status'] = 'revoked';
            $session['receipt_status'] = 'revoked';
            $session['last_error'] = 'capture_epoch_mismatch';
            throw new LogicException('capture_epoch_mismatch: School reporting capture epoch changed or cursor regressed before seal.');
        }

        $changes = $this->collectChangesBetween($h0->epoch, $h0->cursor, $h1->cursor, $session['selection']['school_id']);
        $finalCutSnapshot = $this->collectCutSnapshot($session['selection'], $h1, $changes);
        $finalCutId = (string) Str::uuid7();

        $session['seal_request_key'] = $requestKey;
        $session['status'] = 'sealed';
        $session['final_cut'] = [
            'cut_id' => $finalCutId,
            'epoch' => $h1->epoch,
            'cursor' => $h1->cursor,
            'scan_through_cursor' => $h1->cursor,
        ];
        $session['cuts'][$finalCutId] = $finalCutSnapshot;

        return $this->sealResponse($session);
    }

    public function reconcile(
        string $consumer,
        string $sessionId,
        string $cutId,
        string $consumerRosterDigest,
        string $consumerAggregateDigest,
        string $consumerCoverageDigest,
        array $consumerCounts,
    ): array {
        $this->assertOutsideTransaction();
        $session = &$this->requireSession($consumer, $sessionId);
        $this->refreshRevocationState($session);

        if ($session['status'] === 'revoked') {
            return [
                'verdict' => 'session_revoked',
                'receipt_status' => 'revoked',
                'reason' => $session['last_error'] ?? 'session_revoked',
                'receipt' => null,
            ];
        }
        if ($session['status'] !== 'sealed' || ($session['final_cut']['cut_id'] ?? null) !== $cutId) {
            throw new LogicException('Reconcile requires a sealed source session and its final cut_id.');
        }

        $finalSnapshot = $session['cuts'][$cutId];
        if (($finalSnapshot['counts']['partial_count'] ?? 0) > 0
            || ($finalSnapshot['counts']['missing_count'] ?? 0) > 0
            || ($finalSnapshot['counts']['unknown_before_count'] ?? 0) > 0) {
            return [
                'verdict' => 'coverage_gap',
                'receipt_status' => 'unknown',
                'reason' => 'period_not_closed',
                'receipt' => null,
            ];
        }

        if ($consumerRosterDigest !== $finalSnapshot['roster_digest']
            || $consumerAggregateDigest !== $finalSnapshot['aggregate_digest']
            || $consumerCoverageDigest !== $finalSnapshot['coverage_digest']
            || self::canonical($consumerCounts) !== self::canonical($finalSnapshot['counts'])) {
            return [
                'verdict' => 'mismatch',
                'receipt_status' => 'unknown',
                'reason' => 'digest_mismatch',
                'receipt' => null,
            ];
        }

        if ($session['receipt'] === null) {
            $receiptBody = [
                'protocol' => 'government_reporting_source/2',
                'session_id' => $session['session_id'],
                'generation_id' => $session['generation_id'],
                'consumer' => $session['consumer'],
                'selection_hash' => $session['selection_hash'],
                'registration_hash' => $session['registration_hash'],
                'initial_cut' => $session['initial_cut'],
                'final_cut' => $session['final_cut'],
                'roster_digest' => $finalSnapshot['roster_digest'],
                'aggregate_digest' => $finalSnapshot['aggregate_digest'],
                'coverage_digest' => $finalSnapshot['coverage_digest'],
                'counts' => $finalSnapshot['counts'],
                'synthetic' => $session['synthetic'],
            ];
            $receiptBody['receipt_digest'] = self::digest($receiptBody);
            $session['receipt'] = $receiptBody;
            $session['receipt_status'] = 'valid';
        }

        return [
            'verdict' => 'match',
            'receipt_status' => $session['receipt_status'],
            'receipt' => $session['receipt'],
        ];
    }

    public function release(string $consumer, string $sessionId, string $requestKey, ?string $receiptDigest = null): array
    {
        $this->assertOutsideTransaction();
        $this->assertConsumerAndKey($consumer, $requestKey);
        $session = &$this->requireSession($consumer, $sessionId);

        if ($session['status'] === 'released') {
            if ($session['release_request_key'] !== $requestKey) {
                throw new InvalidArgumentException('idempotency_payload_mismatch: release request key conflicts with already released session.');
            }

            return [
                'session_id' => $session['session_id'],
                'status' => 'released',
                'receipt_status' => $session['receipt_status'],
            ];
        }

        if ($receiptDigest !== null && ($session['receipt']['receipt_digest'] ?? null) !== $receiptDigest) {
            throw new InvalidArgumentException('receipt_digest_mismatch: release receipt digest does not match reconciled receipt.');
        }

        $session['release_request_key'] = $requestKey;
        $session['status'] = 'released';

        return [
            'session_id' => $session['session_id'],
            'status' => 'released',
            'receipt_status' => $session['receipt_status'],
        ];
    }

    /**
     * @param  array<string, mixed>  $selection
     * @param  list<array<string, mixed>>  $changes
     * @return array<string, mixed>
     */
    private function collectCutSnapshot(array $selection, ReportingCaptureCut $cut, array $changes = []): array
    {
        $schools = $this->collectAllSchools($selection['school_id']);
        $roster = [];
        $coverage = [];
        $aggregates = [];

        $completeCount = 0;
        $partialCount = 0;
        $missingCount = 0;
        $unknownBeforeCount = 0;

        foreach ($schools as $school) {
            $schoolId = $school['school_id'];
            $evaluated = $this->evaluateSchoolAtCut($schoolId, $selection, $cut);

            $roster[] = [
                'school_id' => $schoolId,
                'is_active' => $school['is_active'],
                'source_epoch' => $cut->epoch,
                'source_cursor' => $cut->cursor,
            ];
            $coverage[] = $evaluated['coverage'];
            $aggregates[] = $evaluated['aggregate'];

            match ($evaluated['coverage']['completeness']) {
                'complete' => $completeCount++,
                'partial' => $partialCount++,
                'unknown_before' => $unknownBeforeCount++,
                default => $missingCount++,
            };
        }

        $counts = [
            'roster_count' => count($roster),
            'coverage_count' => count($coverage),
            'aggregate_count' => count($aggregates),
            'change_count' => count($changes),
            'complete_count' => $completeCount,
            'partial_count' => $partialCount,
            'missing_count' => $missingCount,
            'unknown_before_count' => $unknownBeforeCount,
        ];

        return [
            'cut' => $cut,
            'roster' => $roster,
            'coverage' => $coverage,
            'aggregates' => $aggregates,
            'changes' => $changes,
            'roster_digest' => self::digest($roster),
            'coverage_digest' => self::digest($coverage),
            'aggregate_digest' => self::digest($aggregates),
            'counts' => $counts,
        ];
    }

    /**
     * @param  array<string, mixed>  $selection
     * @return array{coverage: array<string, mixed>, aggregate: array<string, mixed>}
     */
    private function evaluateSchoolAtCut(string $schoolId, array $selection, ReportingCaptureCut $cut): array
    {
        $kind = $selection['kind'];
        $from = $selection['from'];
        $to = $selection['to'];
        $minCell = (int) $selection['min_cell'];
        $datasets = $kind === 'annual'
            ? ['academic_year', 'contingent_counts', 'report_counts', 'gia']
            : ['contingent_counts', 'daily_activity'];

        $datasetCoverage = [];
        $gaps = [];
        foreach ($datasets as $dataset) {
            $baseline = $this->authority->openingBaselineDate($schoolId, $dataset);
            if ($baseline === null || $from < $baseline) {
                $datasetCoverage[$dataset] = [
                    'completeness' => 'unknown_before',
                    'opening_baseline_date' => $baseline,
                    'closed_at_cursor' => null,
                    'gaps' => ['before_verified_opening_baseline'],
                ];
                $gaps[] = $dataset.':before_verified_opening_baseline';

                continue;
            }

            $closure = $this->authority->periodClosure($schoolId, $dataset, $from, $to, $cut);
            $completeness = $closure['completeness'];
            $datasetGaps = $closure['gaps'];
            $closedAtCursor = $closure['closed_at_cursor'];

            if ($completeness === 'complete' && $closedAtCursor !== null) {
                $postClosureChanges = $this->collectChangesBetween($cut->epoch, $closedAtCursor, $cut->cursor, $schoolId);
                $dependentDatasets = self::DATASET_CAPTURE_DEPENDENCIES[$dataset] ?? [];
                foreach ($postClosureChanges as $change) {
                    if (in_array($change['dataset'], $dependentDatasets, true)) {
                        $completeness = 'partial';
                        $datasetGaps[] = 'period_closure_invalidated_by_capture_change';
                        break;
                    }
                }
            }

            $datasetGaps = array_values(array_unique($datasetGaps));
            sort($datasetGaps, SORT_STRING);
            foreach ($datasetGaps as $gap) {
                $gaps[] = $dataset.':'.$gap;
            }
            $datasetCoverage[$dataset] = [
                'completeness' => $completeness,
                'opening_baseline_date' => $baseline,
                'closed_at_cursor' => $closedAtCursor,
                'gaps' => $datasetGaps,
            ];
        }

        $overallCompleteness = $this->combineCompleteness(array_column($datasetCoverage, 'completeness'));
        $gaps = array_values(array_unique($gaps));
        sort($gaps, SORT_STRING);

        $rawFacts = $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $kind, $from, $to): array {
            if ($kind === 'annual') {
                $academicYear = $this->facts->academicYearOn($schoolId, $to);
                if ($academicYear === null) {
                    return [
                        'academic_year' => null,
                        'contingent_counts' => null,
                        'report_counts' => null,
                    ];
                }
                $contingent = $this->facts->contingentCounts($schoolId, $to, $academicYear['starts_on']);
                $report = $this->facts->reportCounts($schoolId, $academicYear['id'], $to, $academicYear['starts_on']);
                if ($this->attestation !== null) {
                    $report = [
                        ...$report,
                        ...$this->attestation->counts($schoolId, $academicYear['id'], $academicYear['starts_on'], $to),
                    ];
                }

                return [
                    'academic_year' => $academicYear,
                    'contingent_counts' => $contingent,
                    'report_counts' => $report,
                ];
            }

            $year = $this->facts->academicYearOn($schoolId, $to);
            $yearStart = $year['starts_on'] ?? substr($to, 0, 4).'-09-01';
            $contingent = $this->facts->contingentCounts($schoolId, $to, $yearStart);
            $daily = $this->facts->dailyFacts($schoolId, $to);

            return [
                'contingent_counts' => $contingent,
                'daily_activity' => $daily,
            ];
        });

        if ($kind === 'annual' && $rawFacts['academic_year'] === null) {
            $overallCompleteness = 'missing';
            $gaps[] = 'academic_year:missing_academic_year_for_snapshot_date';
            $gaps = array_values(array_unique($gaps));
            sort($gaps, SORT_STRING);
        }

        $suppressedMetrics = null;
        if ($kind === 'daily') {
            $dailyActivity = $rawFacts['daily_activity'];
            $byClass = (array) ($dailyActivity['students_active_by_class'] ?? []);
            $suppressedMetrics = CellSuppression::apply(array_sum($byClass), $byClass, $minCell);
        }

        $coverageRow = [
            'school_id' => $schoolId,
            'kind' => $kind,
            'period_from' => $from,
            'period_to' => $to,
            'source_epoch' => $cut->epoch,
            'source_cursor' => $cut->cursor,
            'completeness' => $overallCompleteness,
            'datasets' => $datasetCoverage,
            'gaps' => $gaps,
        ];

        $aggregateRow = [
            'school_id' => $schoolId,
            'kind' => $kind,
            'period_from' => $from,
            'period_to' => $to,
            'source_epoch' => $cut->epoch,
            'source_cursor' => $cut->cursor,
            'completeness' => $overallCompleteness,
            'facts' => $rawFacts,
            'suppressed' => $suppressedMetrics,
        ];

        return [
            'coverage' => $coverageRow,
            'aggregate' => $aggregateRow,
        ];
    }

    /**
     * @param  list<string>  $statuses
     */
    private function combineCompleteness(array $statuses): string
    {
        if ($statuses === []) {
            return 'missing';
        }
        if (in_array('missing', $statuses, true)) {
            return 'missing';
        }
        if (in_array('unknown_before', $statuses, true)) {
            return 'unknown_before';
        }
        if (in_array('partial', $statuses, true)) {
            return 'partial';
        }

        return 'complete';
    }

    /**
     * @return list<array{school_id: string, is_active: bool}>
     */
    private function collectAllSchools(?string $schoolId): array
    {
        $schools = [];
        $after = null;
        while (true) {
            $batch = $this->schoolChanges->schools($schoolId, $after, self::MAX_PAGE_LIMIT);
            if ($batch === []) {
                break;
            }
            foreach ($batch as $row) {
                $schools[] = $row;
                $after = $row['school_id'];
            }
            if (count($batch) < self::MAX_PAGE_LIMIT) {
                break;
            }
        }

        return $schools;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectChangesBetween(string $epoch, string $afterCursor, string $throughCursor, ?string $schoolId = null): array
    {
        $changes = [
            ...$this->schoolChanges->changesBetween($epoch, $afterCursor, $throughCursor, $schoolId),
            ...$this->contingentChanges->changesBetween($epoch, $afterCursor, $throughCursor, $schoolId),
            ...$this->journalChanges->changesBetween($epoch, $afterCursor, $throughCursor, $schoolId),
        ];

        usort($changes, static fn (array $a, array $b): int => [
            strlen((string) $a['cursor']),
            (string) $a['cursor'],
            (int) $a['ordinal'],
            (string) $a['dataset'],
        ] <=> [
            strlen((string) $b['cursor']),
            (string) $b['cursor'],
            (int) $b['ordinal'],
            (string) $b['dataset'],
        ]);

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function refreshRevocationState(array &$session): void
    {
        if ($session['final_cut'] === null || $session['status'] === 'revoked') {
            return;
        }
        $currentCut = $this->capture->capture();
        $finalEpoch = (string) $session['final_cut']['epoch'];
        $finalCursor = (string) $session['final_cut']['cursor'];

        if ($currentCut->epoch !== $finalEpoch
            || strlen($currentCut->cursor) < strlen($finalCursor)
            || (strlen($currentCut->cursor) === strlen($finalCursor) && strcmp($currentCut->cursor, $finalCursor) < 0)) {
            $session['status'] = 'revoked';
            $session['receipt_status'] = 'revoked';
            $session['last_error'] = 'capture_epoch_changed';

            return;
        }

        if ($currentCut->cursor !== $finalCursor) {
            $postSealChanges = $this->collectChangesBetween(
                $finalEpoch,
                $finalCursor,
                $currentCut->cursor,
                $session['selection']['school_id'],
            );
            if ($postSealChanges !== []) {
                $session['status'] = 'revoked';
                $session['receipt_status'] = 'revoked';
                $session['last_error'] = 'post_seal_capture_mutation';
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function &requireSession(string $consumer, string $sessionId): array
    {
        if ($consumer !== 'government') {
            throw new InvalidArgumentException('Unauthorized source session consumer.');
        }
        if (! isset($this->sessions[$sessionId])) {
            throw new InvalidArgumentException('Unknown source session ID.');
        }

        return $this->sessions[$sessionId];
    }

    /**
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed>
     */
    private function normalizeSelection(array $selection): array
    {
        return [
            'kind' => (string) ($selection['kind'] ?? ''),
            'from' => (string) ($selection['from'] ?? ''),
            'to' => (string) ($selection['to'] ?? ''),
            'school_id' => isset($selection['school_id']) && $selection['school_id'] !== null ? (string) $selection['school_id'] : null,
            'form_version' => (string) ($selection['form_version'] ?? ''),
            'algorithm_version' => (string) ($selection['algorithm_version'] ?? ''),
            'min_cell' => (int) ($selection['min_cell'] ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $selection
     */
    private function validateSelection(array $selection): void
    {
        if (! in_array($selection['kind'], ['daily', 'annual'], true)) {
            throw new InvalidArgumentException('Selection kind must be daily or annual.');
        }
        foreach ([$selection['from'], $selection['to']] as $date) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                || ! CarbonImmutable::canBeCreatedFromFormat($date, 'Y-m-d')
                || CarbonImmutable::parse($date, 'UTC')->toDateString() !== $date) {
                throw new InvalidArgumentException('Selection dates must be valid YYYY-MM-DD strings.');
            }
        }
        if ($selection['from'] > $selection['to']
            || CarbonImmutable::parse($selection['from'])->diffInDays(CarbonImmutable::parse($selection['to'])) >= 366) {
            throw new InvalidArgumentException('Selection interval must be ordered and at most 366 days.');
        }
        if ($selection['school_id'] !== null && ! Str::isUuid($selection['school_id'])) {
            throw new InvalidArgumentException('Selection school_id must be a valid UUID or null.');
        }
        if (trim($selection['form_version']) === '' || trim($selection['algorithm_version']) === '') {
            throw new InvalidArgumentException('Selection form_version and algorithm_version are required.');
        }
        if ($selection['kind'] === 'daily' && $selection['min_cell'] < 5) {
            throw new InvalidArgumentException('Daily selection requires min_cell >= 5.');
        }
        if ($selection['kind'] === 'annual' && $selection['min_cell'] < 1) {
            throw new InvalidArgumentException('Annual selection requires min_cell >= 1.');
        }
    }

    private function assertConsumerAndKey(string $consumer, string $requestKey): void
    {
        if ($consumer !== 'government') {
            throw new InvalidArgumentException('Only the government consumer may open or mutate a reporting source session.');
        }
        if (trim($requestKey) === '' || strlen($requestKey) > 160) {
            throw new InvalidArgumentException('A non-empty bounded requestKey is required.');
        }
    }

    private function assertOutsideTransaction(): void
    {
        if (DB::getFacadeApplication()?->bound('db') === true && DB::transactionLevel() !== 0) {
            throw new LogicException('Authoritative school facts source session operations must run outside a SQL transaction.');
        }
    }

    private function encodeCursor(
        int $offset,
        string $sessionId,
        string $cutId,
        string $stream,
        ?string $schoolId,
        string $selectionHash,
    ): string {
        $payload = [
            'offset' => $offset,
            'session_id' => $sessionId,
            'cut_id' => $cutId,
            'stream' => $stream,
            'school_id' => $schoolId,
            'selection_hash' => $selectionHash,
        ];
        $payload['mac'] = self::digest($payload);

        return base64_encode(self::canonical($payload));
    }

    private function decodeCursor(
        string $cursor,
        string $sessionId,
        string $cutId,
        string $stream,
        ?string $schoolId,
        string $selectionHash,
    ): int {
        $raw = base64_decode($cursor, true);
        if (! is_string($raw) || $raw === '') {
            throw new InvalidArgumentException('cursor_scope_mismatch: malformed pagination cursor.');
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('cursor_scope_mismatch: invalid pagination cursor payload.');
        }
        $mac = $decoded['mac'] ?? null;
        unset($decoded['mac']);
        if (! is_string($mac) || $mac !== self::digest($decoded)
            || ($decoded['session_id'] ?? null) !== $sessionId
            || ($decoded['cut_id'] ?? null) !== $cutId
            || ($decoded['stream'] ?? null) !== $stream
            || ($decoded['school_id'] ?? null) !== $schoolId
            || ($decoded['selection_hash'] ?? null) !== $selectionHash
            || ! is_int($decoded['offset'] ?? null)
            || $decoded['offset'] < 0) {
            throw new InvalidArgumentException('cursor_scope_mismatch: pagination cursor does not match session, cut, stream, school, or selection.');
        }

        return $decoded['offset'];
    }

    /**
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private function openResponse(array $session): array
    {
        return [
            'session_id' => $session['session_id'],
            'generation_id' => $session['generation_id'],
            'status' => $session['status'],
            'initial_cut' => $session['initial_cut'],
            'selection_hash' => $session['selection_hash'],
            'registration_hash' => $session['registration_hash'],
            'synthetic' => $session['synthetic'],
            'expires_at' => $session['expires_at'],
        ];
    }

    /**
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private function sealResponse(array $session): array
    {
        $finalCutId = $session['final_cut']['cut_id'];
        $finalSnapshot = $session['cuts'][$finalCutId];

        return [
            'session_id' => $session['session_id'],
            'generation_id' => $session['generation_id'],
            'status' => 'sealed',
            'initial_cut' => $session['initial_cut'],
            'final_cut' => $session['final_cut'],
            'selection_hash' => $session['selection_hash'],
            'registration_hash' => $session['registration_hash'],
            'roster_digest' => $finalSnapshot['roster_digest'],
            'coverage_digest' => $finalSnapshot['coverage_digest'],
            'aggregate_digest' => $finalSnapshot['aggregate_digest'],
            'counts' => $finalSnapshot['counts'],
            'synthetic' => $session['synthetic'],
        ];
    }

    public static function canonical(mixed $value): string
    {
        $sort = static function (mixed $item) use (&$sort): mixed {
            if (is_array($item)) {
                if (! array_is_list($item)) {
                    ksort($item, SORT_STRING);
                }

                return array_map($sort, $item);
            }

            return $item;
        };

        return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function digest(mixed $value): string
    {
        return 'sha256:'.hash('sha256', self::canonical($value));
    }
}
