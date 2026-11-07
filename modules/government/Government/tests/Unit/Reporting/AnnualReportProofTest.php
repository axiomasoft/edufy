<?php

declare(strict_types=1);

namespace Government\Tests\Unit\Reporting;

use Government\Domain\Ministry\ValueObjects\JurisdictionAuthorityCut;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Reporting\AnnualReportProof;
use Government\Tests\Fixtures\SyntheticAnnualSource;
use PHPUnit\Framework\TestCase;

final class AnnualReportProofTest extends TestCase
{
    public function test_content_and_coverage_are_bound_but_submission_and_observation_times_are_separate(): void
    {
        $a = SyntheticAnnualSource::bundle('01920000-0000-7000-8000-000000000001', '01920000-0000-7000-8000-000000000002');
        $b = clone $a;
        $b->submitted_at = '2026-08-01T00:00:00Z';
        $b->source_provenance = array_map(static fn ($m) => $m + ['computed_at' => '2026-08-01T00:00:00Z'], $b->source_provenance);
        self::assertSame(AnnualReportProof::digest(AnnualReportProof::basis($a)), AnnualReportProof::digest(AnnualReportProof::basis($b)));
        $b->students_total++;
        self::assertNotSame(AnnualReportProof::digest(AnnualReportProof::basis($a)), AnnualReportProof::digest(AnnualReportProof::basis($b)));
        $b = clone $a;
        $b->source_provenance = [...$b->source_provenance, 'annual_basis' => ['coverage_digest' => 'synthetic-other']];
        self::assertNotSame(AnnualReportProof::digest(AnnualReportProof::basis($a)), AnnualReportProof::digest(AnnualReportProof::basis($b)));
    }

    public function test_canonical_object_order_is_stable_and_list_order_is_significant(): void
    {
        self::assertSame(AnnualReportProof::digest(['b' => ['y' => 2, 'x' => 1], 'a' => 0]), AnnualReportProof::digest(['a' => 0, 'b' => ['x' => 1, 'y' => 2]]));
        self::assertNotSame(AnnualReportProof::digest(['a', 'b']), AnnualReportProof::digest(['b', 'a']));
    }

    public function test_a_self_consistent_receipt_for_another_output_or_session_is_refused(): void
    {
        $m = ['session_id' => 'synthetic-session', 'generation_id' => 'synthetic-generation', 'status' => 'sealed', 'output_digest' => 'root', 'scope_count' => 2];
        $bound = $m;
        unset($bound['status']);
        $r = ['session_id' => $m['session_id'], 'generation_id' => $m['generation_id'], 'manifest_digest' => AnnualReportProof::digest($bound),
            'output_digest' => 'root', 'scope_count' => 2, 'verdict' => 'match', 'receipt_status' => 'valid'];
        AnnualReportProof::receipt($r, $m, 'root', 2);
        foreach (['session_id' => 'other', 'generation_id' => 'other', 'manifest_digest' => 'other', 'receipt_status' => 'unknown', 'scope_count' => 1, 'output_digest' => 'other'] as $key => $value) {
            try {
                AnnualReportProof::receipt(array_replace($r, [$key => $value]), $m, 'root', 2);
                self::fail('Mismatched receipt accepted: '.$key);
            } catch (\LogicException $e) {
                self::assertStringContainsString('reconciliation', $e->getMessage());
            }
        }
    }

    public function test_unknown_coverage_foreign_cuts_and_incomplete_scan_cannot_qualify_a_manifest(): void
    {
        $id = '01920000-0000-7000-8000-000000000001';
        $g = (new GovProjectionGeneration)->setDateFormat('Y-m-d H:i:s')->fill(['id' => $id, 'window_from' => '2026-06-30']);
        $cut = new JurisdictionAuthorityCut($id, '42');
        $m = ['protocol' => 'government_reporting_source/1', 'consumer' => 'government', 'purpose' => 'government.reporting.capture',
            'generation_id' => $id, 'snapshot_date' => '2026-06-30', 'session_id' => $id, 'source_epoch' => $id, 'cut_id' => $id,
            'initial_cursor' => '7', 'final_cursor' => '9', 'scan_through_cursor' => '9', 'status' => 'sealed',
            'authority' => ['epoch' => $id, 'cursor' => '42'], 'authority_digest' => AnnualReportProof::digest([]), 'scope_count' => 0,
            'coverage' => 'complete', 'roster' => 'complete', 'authority_reconciliation' => 'complete',
            'datasets' => ['academic_year', 'contingent_counts', 'report_counts', 'gia']];
        foreach (['selection_hash', 'registration_hash', 'roster_digest', 'aggregate_digest', 'coverage_digest', 'output_digest'] as $key) {
            $m[$key] = AnnualReportProof::digest(['synthetic', $key]);
        }
        AnnualReportProof::manifest($m, $g, $cut, []);
        foreach (['coverage' => 'unknown', 'roster' => 'partial', 'authority_reconciliation' => 'unknown',
            'authority' => ['epoch' => $id, 'cursor' => '41'], 'authority_digest' => AnnualReportProof::digest(['extra']),
            'scan_through_cursor' => '8', 'scope_count' => 1, 'datasets' => ['academic_year', 'contingent_counts', 'report_counts'],
            'final_cursor' => '6', 'session_id' => '', 'registration_hash' => 'unknown'] as $key => $value) {
            try {
                AnnualReportProof::manifest(array_replace($m, [$key => $value]), $g, $cut, []);
                self::fail('Incomplete or foreign source proof accepted: '.$key);
            } catch (\LogicException $e) {
                self::assertStringContainsString('Annual', $e->getMessage());
            }
        }
    }
}
