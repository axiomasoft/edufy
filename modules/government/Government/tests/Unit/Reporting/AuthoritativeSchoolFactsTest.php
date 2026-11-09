<?php

declare(strict_types=1);

namespace Government\Tests\Unit\Reporting;

use Government\Domain\Ministry\ValueObjects\JurisdictionAuthorityCut;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Reporting\AnnualReportProof;
use Government\Domain\Reporting\GovernmentAnnualReportSource;
use Government\Tests\Support\SyntheticGovernmentReportingSourceSessionPort;
use LogicException;
use PHPUnit\Framework\TestCase;

final class AuthoritativeSchoolFactsTest extends TestCase
{
    public function test_government_annual_report_source_preserves_authoritative_school_facts_and_provenance(): void
    {
        $port = new SyntheticGovernmentReportingSourceSessionPort;
        $school = '01920000-0000-7000-8000-000000000301';
        $ministry = '01920000-0000-7000-8000-000000000302';
        $genId = '01920000-0000-7000-8000-000000000303';

        $port->seedSchool($school, '2026-06-30', 24, 9, 'complete');

        $source = new GovernmentAnnualReportSource($port);
        $generation = (new GovProjectionGeneration)->setDateFormat('Y-m-d H:i:s')->fill([
            'id' => $genId,
            'window_from' => '2026-06-30',
        ]);
        $cut = new JurisdictionAuthorityCut($genId, '4');
        $jurisdictions = [$school => $ministry];

        $manifest = $source->manifest($generation, $cut, $jurisdictions);
        $snapshot = $source->snapshot($manifest, $school);

        self::assertSame('complete', $snapshot->completeness);
        self::assertSame(24, $snapshot->students_total);
        self::assertSame(['1' => 24], $snapshot->students_by_grade);
        self::assertSame(9, $snapshot->staff_total);
        self::assertSame(4, $snapshot->certificates_issued_count);
        self::assertSame(1, $snapshot->certificates_with_honors_count);
        self::assertSame(4, $snapshot->gia_participants_count);
        self::assertSame(4, $snapshot->gia_passed_count);
        self::assertArrayHasKey('contingent_counts', $snapshot->source_provenance);
        self::assertArrayHasKey('report_counts', $snapshot->source_provenance);
        self::assertArrayHasKey('annual_basis', $snapshot->source_provenance);
        AnnualReportProof::snapshot($snapshot, $manifest, $school, $ministry);
    }

    public function test_incomplete_school_dataset_is_rejected_by_annual_source_session(): void
    {
        $port = new SyntheticGovernmentReportingSourceSessionPort;
        $school = '01920000-0000-7000-8000-000000000311';
        $ministry = '01920000-0000-7000-8000-000000000312';
        $genId = '01920000-0000-7000-8000-000000000313';

        $port->seedSchool($school, '2026-06-30', 18, 6, 'complete', ['gia' => 'partial']);

        $source = new GovernmentAnnualReportSource($port);
        $generation = (new GovProjectionGeneration)->setDateFormat('Y-m-d H:i:s')->fill([
            'id' => $genId,
            'window_from' => '2026-06-30',
        ]);
        $cut = new JurisdictionAuthorityCut($genId, '5');

        try {
            $source->manifest($generation, $cut, [$school => $ministry]);
            self::fail('Incomplete GIA dataset must fail closed with coverage_gap.');
        } catch (LogicException $e) {
            self::assertStringContainsString('coverage_gap', $e->getMessage());
        }
    }
}
