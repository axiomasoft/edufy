<?php

declare(strict_types=1);

namespace Government\Tests\Support;

use Government\Domain\Reporting\AnnualReportProof;
use Government\Domain\Reporting\GovernmentReportingSourceSessionPort;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use OverflowException;

/**
 * EXPLICIT SYNTHETIC Source Sessions v2 producer witness for Government reporting tests (H03 / M4-M9).
 */
final class SyntheticGovernmentReportingSourceSessionPort implements GovernmentReportingSourceSessionPort
{
    public string $epoch = '01920000-0000-7000-8000-000000000777';

    public int $cursor = 10;

    public string $registrationHash = 'sha256:2222222222222222222222222222222222222222222222222222222222222222';

    /** @var array<string, array<string, mixed>> */
    private array $schools = [];

    /** @var list<array<string, mixed>> */
    private array $changes = [];

    /** @var array<string, array<string, mixed>> */
    private array $sessions = [];

    /** @var array<string, string> */
    private array $openRequests = [];

    public ?\Closure $beforeSeal = null;

    public bool $corruptSealedDigest = false;

    public function seedSchool(
        string $schoolId,
        string $snapshotDate = '2026-06-30',
        int $studentsTotal = 18,
        int $staffTotal = 6,
        string $completeness = 'complete',
        array $datasetCompleteness = [],
    ): void {
        $datasets = [];
        foreach (['academic_year', 'contingent_counts', 'report_counts', 'gia'] as $ds) {
            $dsComp = $datasetCompleteness[$ds] ?? $completeness;
            $datasets[$ds] = [
                'completeness' => $dsComp,
                'opening_baseline_date' => '2025-09-01',
                'closed_at_cursor' => (string) $this->cursor,
                'gaps' => $dsComp === 'complete' ? [] : ['period_not_closed'],
            ];
        }

        $this->schools[$schoolId] = [
            'school_id' => $schoolId,
            'is_active' => true,
            'snapshot_date' => $snapshotDate,
            'completeness' => $completeness,
            'datasets' => $datasets,
            'gaps' => $completeness === 'complete' ? [] : ['period_not_closed'],
            'facts' => [
                'academic_year' => [
                    'id' => '01920000-0000-7000-8000-0000000005a1',
                    'name' => '2025/2026',
                    'starts_on' => '2025-09-01',
                ],
                'contingent_counts' => [
                    'students_total' => $studentsTotal,
                    'students_by_grade' => ['1' => $studentsTotal],
                    'admissions_count' => 2,
                    'withdrawals_count' => 0,
                    'graduates_count' => 1,
                    'staff_total' => $staffTotal,
                ],
                'report_counts' => [
                    'gia_participants_count' => 4,
                    'gia_passed_count' => 4,
                    'certificates_issued_count' => 4,
                    'certificates_with_honors_count' => 1,
                    'staff_by_category' => [],
                ],
            ],
        ];
        ksort($this->schools, SORT_STRING);
    }

    public function mutateSchoolInFlight(
        string $schoolId,
        string $dataset,
        string $operation = 'UPDATE',
        ?int $newStudentsTotal = null,
        ?string $newCompleteness = null,
    ): void {
        $this->cursor++;
        if ($operation === 'DELETE') {
            unset($this->schools[$schoolId]);
        } else {
            if (! isset($this->schools[$schoolId])) {
                $this->seedSchool($schoolId, '2026-06-30', $newStudentsTotal ?? 15, 5, $newCompleteness ?? 'complete');
            } else {
                if ($newStudentsTotal !== null) {
                    $this->schools[$schoolId]['facts']['contingent_counts']['students_total'] = $newStudentsTotal;
                    $this->schools[$schoolId]['facts']['contingent_counts']['students_by_grade'] = ['1' => $newStudentsTotal];
                }
                if ($newCompleteness !== null) {
                    $this->schools[$schoolId]['completeness'] = $newCompleteness;
                    $this->schools[$schoolId]['datasets'][$dataset]['completeness'] = $newCompleteness;
                    if ($newCompleteness !== 'complete') {
                        $this->schools[$schoolId]['gaps'] = [$dataset.':period_closure_invalidated_by_capture_change'];
                    }
                }
            }
        }
        ksort($this->schools, SORT_STRING);

        $this->changes[] = [
            'epoch' => $this->epoch,
            'cursor' => (string) $this->cursor,
            'ordinal' => count($this->changes) + 1,
            'owner' => 'School',
            'dataset' => $dataset,
            'operation' => $operation,
            'before_school_id' => $operation === 'INSERT' ? null : $schoolId,
            'after_school_id' => $operation === 'DELETE' ? null : $schoolId,
            'affected_school_ids' => [$schoolId],
        ];
    }

    public function open(string $requestKey, string $generationId, array $selection): array
    {
        $this->assertOutsideTransaction();
        $selectionHash = AnnualReportProof::digest($selection);
        if (isset($this->openRequests[$requestKey])) {
            $sessionId = $this->openRequests[$requestKey];
            $existing = $this->sessions[$sessionId];
            if ($existing['generation_id'] !== $generationId || $existing['selection_hash'] !== $selectionHash) {
                throw new InvalidArgumentException('idempotency_payload_mismatch: open requestKey reused with different payload.');
            }

            return [
                'session_id' => $existing['session_id'],
                'generation_id' => $existing['generation_id'],
                'status' => $existing['status'],
                'initial_cut' => $existing['initial_cut'],
                'selection_hash' => $existing['selection_hash'],
                'registration_hash' => $existing['registration_hash'],
                'synthetic' => true,
            ];
        }

        $sessionId = (string) Str::uuid7();
        $initialCutId = (string) Str::uuid7();
        $h0Cursor = (string) $this->cursor;

        $session = [
            'session_id' => $sessionId,
            'generation_id' => $generationId,
            'open_request_key' => $requestKey,
            'seal_request_key' => null,
            'release_request_key' => null,
            'selection' => $selection,
            'selection_hash' => $selectionHash,
            'registration_hash' => $this->registrationHash,
            'status' => 'ready',
            'receipt_status' => 'unknown',
            'initial_cut' => [
                'cut_id' => $initialCutId,
                'epoch' => $this->epoch,
                'cursor' => $h0Cursor,
                'scan_through_cursor' => $h0Cursor,
            ],
            'final_cut' => null,
            'cuts' => [
                $initialCutId => $this->snapshotAtCurrentState($h0Cursor, []),
            ],
            'receipt' => null,
        ];
        $this->sessions[$sessionId] = $session;
        $this->openRequests[$requestKey] = $sessionId;

        return [
            'session_id' => $sessionId,
            'generation_id' => $generationId,
            'status' => 'ready',
            'initial_cut' => $session['initial_cut'],
            'selection_hash' => $selectionHash,
            'registration_hash' => $this->registrationHash,
            'synthetic' => true,
        ];
    }

    public function status(string $sessionId): array
    {
        $this->assertOutsideTransaction();
        if (! isset($this->sessions[$sessionId])) {
            throw new InvalidArgumentException('Unknown session_id.');
        }
        $session = &$this->sessions[$sessionId];
        if ($session['final_cut'] !== null && (string) $this->cursor !== $session['final_cut']['cursor']) {
            $session['status'] = 'revoked';
            $session['receipt_status'] = 'revoked';
        }

        return [
            'session_id' => $session['session_id'],
            'generation_id' => $session['generation_id'],
            'status' => $session['status'],
            'initial_cut' => $session['initial_cut'],
            'final_cut' => $session['final_cut'],
            'receipt_status' => $session['receipt_status'],
            'synthetic' => true,
        ];
    }

    public function page(
        string $sessionId,
        string $cutId,
        string $stream,
        ?string $schoolId = null,
        ?string $cursor = null,
        int $limit = 100,
    ): array {
        $this->assertOutsideTransaction();
        if ($limit < 1 || $limit > 128) {
            throw new InvalidArgumentException('page_limit_exceeded');
        }
        if (! isset($this->sessions[$sessionId])) {
            throw new InvalidArgumentException('Unknown session_id.');
        }
        $session = $this->sessions[$sessionId];
        if (! isset($session['cuts'][$cutId])) {
            throw new InvalidArgumentException('Unknown cut_id.');
        }
        if ($stream === 'changes' && ($session['final_cut']['cut_id'] ?? null) !== $cutId) {
            throw new InvalidArgumentException('Changes stream requires final_cut.');
        }

        $offset = 0;
        if ($cursor !== null) {
            $decoded = json_decode((string) base64_decode($cursor, true), true);
            if (! is_array($decoded)
                || ($decoded['session_id'] ?? null) !== $sessionId
                || ($decoded['cut_id'] ?? null) !== $cutId
                || ($decoded['stream'] ?? null) !== $stream
                || ($decoded['school_id'] ?? null) !== $schoolId
                || ($decoded['selection_hash'] ?? null) !== $session['selection_hash']) {
                throw new InvalidArgumentException('cursor_scope_mismatch');
            }
            $offset = (int) $decoded['offset'];
        }

        $rows = $session['cuts'][$cutId][$stream] ?? [];
        if ($schoolId !== null) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $stream === 'changes'
                ? in_array($schoolId, $r['affected_school_ids'] ?? [], true)
                : ($r['school_id'] ?? null) === $schoolId));
        }

        $slice = array_slice($rows, $offset, $limit);
        foreach ($slice as $row) {
            if (strlen(json_encode($row, JSON_THROW_ON_ERROR)) > 524288) {
                throw new OverflowException('row_too_large');
            }
        }
        $nextOffset = $offset + count($slice);
        $hasMore = $nextOffset < count($rows);
        $nextCursor = $hasMore ? base64_encode(json_encode([
            'offset' => $nextOffset,
            'session_id' => $sessionId,
            'cut_id' => $cutId,
            'stream' => $stream,
            'school_id' => $schoolId,
            'selection_hash' => $session['selection_hash'],
        ], JSON_THROW_ON_ERROR)) : null;

        return [
            'rows' => $slice,
            'next_cursor' => $nextCursor,
            'has_more' => $hasMore,
        ];
    }

    public function seal(string $sessionId, string $requestKey): array
    {
        $this->assertOutsideTransaction();
        if (! isset($this->sessions[$sessionId])) {
            throw new InvalidArgumentException('Unknown session_id.');
        }
        $session = &$this->sessions[$sessionId];
        if ($session['status'] === 'sealed') {
            if ($session['seal_request_key'] !== $requestKey) {
                throw new InvalidArgumentException('idempotency_payload_mismatch');
            }

            return $this->sealPayload($session);
        }

        if ($this->beforeSeal !== null) {
            ($this->beforeSeal)($this);
        }

        $h0 = (int) $session['initial_cut']['cursor'];
        $h1 = $this->cursor;
        $changesInWindow = array_values(array_filter(
            $this->changes,
            static fn (array $c): bool => (int) $c['cursor'] > $h0 && (int) $c['cursor'] <= $h1,
        ));

        $finalCutId = (string) Str::uuid7();
        $finalSnapshot = $this->snapshotAtCurrentState((string) $h1, $changesInWindow);
        if ($this->corruptSealedDigest) {
            $finalSnapshot['aggregate_digest'] = 'sha256:'.str_repeat('f', 64);
        }

        $session['seal_request_key'] = $requestKey;
        $session['status'] = 'sealed';
        $session['final_cut'] = [
            'cut_id' => $finalCutId,
            'epoch' => $this->epoch,
            'cursor' => (string) $h1,
            'scan_through_cursor' => (string) $h1,
        ];
        $session['cuts'][$finalCutId] = $finalSnapshot;

        return $this->sealPayload($session);
    }

    public function reconcile(
        string $sessionId,
        string $cutId,
        string $consumerRosterDigest,
        string $consumerAggregateDigest,
        string $consumerCoverageDigest,
        array $consumerCounts,
    ): array {
        $this->assertOutsideTransaction();
        $session = &$this->sessions[$sessionId];
        if ((string) $this->cursor !== $session['final_cut']['cursor']) {
            $session['status'] = 'revoked';
            $session['receipt_status'] = 'revoked';

            return [
                'verdict' => 'session_revoked',
                'receipt_status' => 'revoked',
                'reason' => 'post_seal_capture_mutation',
                'receipt' => null,
            ];
        }

        $finalSnapshot = $session['cuts'][$cutId];
        if ($consumerRosterDigest !== $finalSnapshot['roster_digest']
            || $consumerAggregateDigest !== $finalSnapshot['aggregate_digest']
            || $consumerCoverageDigest !== $finalSnapshot['coverage_digest']
            || AnnualReportProof::canonical($consumerCounts) !== AnnualReportProof::canonical($finalSnapshot['counts'])) {
            return [
                'verdict' => 'mismatch',
                'receipt_status' => 'unknown',
                'reason' => 'digest_mismatch',
                'receipt' => null,
            ];
        }

        if ($session['receipt'] === null) {
            $receipt = [
                'session_id' => $sessionId,
                'generation_id' => $session['generation_id'],
                'cut_id' => $cutId,
                'roster_digest' => $consumerRosterDigest,
                'aggregate_digest' => $consumerAggregateDigest,
                'coverage_digest' => $consumerCoverageDigest,
            ];
            $receipt['receipt_digest'] = AnnualReportProof::digest($receipt);
            $session['receipt'] = $receipt;
            $session['receipt_status'] = 'valid';
        }

        return [
            'verdict' => 'match',
            'receipt_status' => 'valid',
            'receipt' => $session['receipt'],
        ];
    }

    public function release(string $sessionId, string $requestKey, ?string $receiptDigest = null): array
    {
        $this->assertOutsideTransaction();
        $session = &$this->sessions[$sessionId];
        if ($receiptDigest !== null && ($session['receipt']['receipt_digest'] ?? null) !== $receiptDigest) {
            throw new InvalidArgumentException('receipt_digest_mismatch');
        }
        $session['release_request_key'] = $requestKey;
        $session['status'] = 'released';

        return [
            'session_id' => $sessionId,
            'status' => 'released',
            'receipt_status' => $session['receipt_status'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $changes
     * @return array<string, mixed>
     */
    private function snapshotAtCurrentState(string $cursor, array $changes): array
    {
        $roster = [];
        $coverage = [];
        $aggregates = [];
        $complete = 0;
        $partial = 0;
        $missing = 0;
        $unknownBefore = 0;

        foreach ($this->schools as $schoolId => $school) {
            $roster[] = [
                'school_id' => $schoolId,
                'is_active' => $school['is_active'],
                'source_epoch' => $this->epoch,
                'source_cursor' => $cursor,
            ];
            $coverage[] = [
                'school_id' => $schoolId,
                'kind' => 'annual',
                'period_from' => $school['snapshot_date'],
                'period_to' => $school['snapshot_date'],
                'source_epoch' => $this->epoch,
                'source_cursor' => $cursor,
                'completeness' => $school['completeness'],
                'datasets' => $school['datasets'],
                'gaps' => $school['gaps'],
            ];
            $aggregates[] = [
                'school_id' => $schoolId,
                'kind' => 'annual',
                'period_from' => $school['snapshot_date'],
                'period_to' => $school['snapshot_date'],
                'source_epoch' => $this->epoch,
                'source_cursor' => $cursor,
                'completeness' => $school['completeness'],
                'facts' => $school['facts'],
                'suppressed' => null,
            ];
            match ($school['completeness']) {
                'complete' => $complete++,
                'partial' => $partial++,
                'unknown_before' => $unknownBefore++,
                default => $missing++,
            };
        }

        return [
            'roster' => $roster,
            'coverage' => $coverage,
            'aggregates' => $aggregates,
            'changes' => $changes,
            'roster_digest' => AnnualReportProof::digest($roster),
            'coverage_digest' => AnnualReportProof::digest($coverage),
            'aggregate_digest' => AnnualReportProof::digest($aggregates),
            'counts' => [
                'roster_count' => count($roster),
                'coverage_count' => count($coverage),
                'aggregate_count' => count($aggregates),
                'change_count' => count($changes),
                'complete_count' => $complete,
                'partial_count' => $partial,
                'missing_count' => $missing,
                'unknown_before_count' => $unknownBefore,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private function sealPayload(array $session): array
    {
        $finalCutId = $session['final_cut']['cut_id'];
        $snap = $session['cuts'][$finalCutId];

        return [
            'session_id' => $session['session_id'],
            'generation_id' => $session['generation_id'],
            'status' => 'sealed',
            'initial_cut' => $session['initial_cut'],
            'final_cut' => $session['final_cut'],
            'selection_hash' => $session['selection_hash'],
            'registration_hash' => $session['registration_hash'],
            'roster_digest' => $snap['roster_digest'],
            'coverage_digest' => $snap['coverage_digest'],
            'aggregate_digest' => $snap['aggregate_digest'],
            'counts' => $snap['counts'],
            'synthetic' => true,
        ];
    }

    private function assertOutsideTransaction(): void
    {
        if (DB::getFacadeApplication()?->bound('db') === true && DB::transactionLevel() !== 0) {
            throw new LogicException('Synthetic source session port called inside an open SQL transaction.');
        }
    }
}
