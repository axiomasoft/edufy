<?php

declare(strict_types=1);

namespace Government\Tests\Unit\Reporting;

use Government\Domain\Ministry\ValueObjects\JurisdictionAuthorityCut;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Reporting\AnnualReportHeadPublication;
use Government\Domain\Reporting\AnnualReportProof;
use Government\Domain\Reporting\UnavailableAnnualReportSource;
use Government\Tests\Fixtures\SyntheticAnnualSource;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class AnnualReportHeadPublicationTest extends TestCase
{
    public function test_unavailable_annual_report_source_fails_closed_for_manifest_snapshot_reconcile_status_and_release(): void
    {
        $source = new UnavailableAnnualReportSource;
        $id = '01920000-0000-7000-8000-000000000101';
        $generation = (new GovProjectionGeneration)->setDateFormat('Y-m-d H:i:s')->fill([
            'id' => $id,
            'window_from' => '2026-06-30',
        ]);
        $cut = new JurisdictionAuthorityCut($id, '1');

        foreach ([
            fn () => $source->manifest($generation, $cut, []),
            fn () => $source->snapshot([], $id),
            fn () => $source->reconcile([], 'digest', 0),
            fn () => $source->assertCurrent([]),
            fn () => $source->release([], []),
        ] as $call) {
            try {
                $call();
                self::fail('UnavailableAnnualReportSource must fail closed.');
            } catch (LogicException $e) {
                self::assertStringContainsString('M4/M5/M6/M8', $e->getMessage());
            }
        }
    }

    public function test_annual_report_proof_binds_manifest_and_reconcile_receipt_to_generation_and_jurisdiction_cut(): void
    {
        $id = '01920000-0000-7000-8000-000000000102';
        $school = '01920000-0000-7000-8000-000000000103';
        $ministry = '01920000-0000-7000-8000-000000000104';
        $generation = (new GovProjectionGeneration)->setDateFormat('Y-m-d H:i:s')->fill([
            'id' => $id,
            'window_from' => '2026-06-30',
        ]);
        $cut = new JurisdictionAuthorityCut($id, '15');
        $jurisdictions = [$school => $ministry];
        $bundle = SyntheticAnnualSource::bundle($school, $ministry);
        $basisDigest = AnnualReportProof::digest(AnnualReportProof::basis($bundle));
        $outputDigest = 'sha256:'.hash('sha256', AnnualReportProof::canonical([
            'school_id' => $school,
            'basis_digest' => $basisDigest,
        ])."\n");

        $manifest = [
            'protocol' => 'government_reporting_source/1',
            'consumer' => 'government',
            'purpose' => 'government.reporting.capture',
            'generation_id' => $id,
            'snapshot_date' => '2026-06-30',
            'session_id' => $id,
            'source_epoch' => $id,
            'cut_id' => $id,
            'initial_cursor' => '10',
            'final_cursor' => '12',
            'scan_through_cursor' => '12',
            'status' => 'sealed',
            'authority' => ['epoch' => $id, 'cursor' => '15'],
            'authority_digest' => AnnualReportProof::digest($jurisdictions),
            'scope_count' => 1,
            'coverage' => 'complete',
            'roster' => 'complete',
            'authority_reconciliation' => 'complete',
            'datasets' => ['academic_year', 'contingent_counts', 'report_counts', 'gia'],
            'selection_hash' => AnnualReportProof::digest(['selection', $id]),
            'registration_hash' => AnnualReportProof::digest(['registration', $id]),
            'roster_digest' => AnnualReportProof::digest([$school]),
            'aggregate_digest' => $basisDigest,
            'coverage_digest' => AnnualReportProof::digest([$school => 'complete']),
            'output_digest' => $outputDigest,
        ];

        AnnualReportProof::manifest($manifest, $generation, $cut, $jurisdictions);

        $bound = $manifest;
        unset($bound['status']);
        $receipt = [
            'session_id' => $id,
            'generation_id' => $id,
            'manifest_digest' => AnnualReportProof::digest($bound),
            'output_digest' => $outputDigest,
            'scope_count' => 1,
            'verdict' => 'match',
            'receipt_status' => 'valid',
        ];
        AnnualReportProof::receipt($receipt, $manifest, $outputDigest, 1);

        $ref = new ReflectionClass(AnnualReportHeadPublication::class);
        self::assertTrue($ref->isFinal());
        self::assertTrue($ref->hasMethod('admit'));
        self::assertTrue($ref->hasMethod('advanceStep'));
        self::assertTrue($ref->hasMethod('runToCompletion'));
        self::assertTrue($ref->hasMethod('headGenerationId'));
        self::assertTrue($ref->hasMethod('exportPublishedRows'));
    }
}
