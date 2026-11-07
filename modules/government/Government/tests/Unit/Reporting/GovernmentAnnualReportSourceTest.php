<?php

declare(strict_types=1);

namespace Government\Tests\Unit\Reporting;

use Government\Domain\Ministry\ValueObjects\JurisdictionAuthorityCut;
use Government\Domain\Models\GovProjectionGeneration;
use Government\Domain\Reporting\AnnualReportProof;
use Government\Domain\Reporting\GovernmentAnnualReportSource;
use Government\Domain\Reporting\UnavailableGovernmentReportingSourceSessionPort;
use Government\Tests\Support\SyntheticGovernmentReportingSourceSessionPort;
use LogicException;
use PHPUnit\Framework\TestCase;

final class GovernmentAnnualReportSourceTest extends TestCase
{
    public function test_default_unavailable_source_session_port_fails_closed(): void
    {
        $source = new GovernmentAnnualReportSource(new UnavailableGovernmentReportingSourceSessionPort);
        $id = '01920000-0000-7000-8000-000000000201';
        $generation = (new GovProjectionGeneration)->setDateFormat('Y-m-d H:i:s')->fill([
            'id' => $id,
            'window_from' => '2026-06-30',
        ]);
        $cut = new JurisdictionAuthorityCut($id, '1');

        try {
            $source->manifest($generation, $cut, []);
            self::fail('Default source session port must fail closed when M4/M5/M6/M8/M9 are unattached.');
        } catch (LogicException $e) {
            self::assertStringContainsString('M4/M5/M6/M8/M9', $e->getMessage());
        }
    }

    public function test_multi_page_source_session_catches_up_in_flight_changes_intersects_jurisdiction_and_reconciles(): void
    {
        $port = new SyntheticGovernmentReportingSourceSessionPort;
        $schoolA = '01920000-0000-7000-8000-0000000002a0';
        $schoolB = '01920000-0000-7000-8000-0000000002b0';
        $schoolOut = '01920000-0000-7000-8000-0000000002c0';
        $ministry = '01920000-0000-7000-8000-0000000002d0';

        // At H0 only schoolB and schoolOut exist; schoolA (smaller UUID) arrives during (H0, H1] before seal.
        $port->seedSchool($schoolB, '2026-06-30', 12);
        $port->seedSchool($schoolOut, '2026-06-30', 8);
        $port->beforeSeal = static function (SyntheticGovernmentReportingSourceSessionPort $p) use ($schoolA, $schoolB): void {
            $p->mutateSchoolInFlight($schoolA, 'contingent_counts', 'INSERT', 15, 'complete');
            $p->mutateSchoolInFlight($schoolB, 'contingent_counts', 'UPDATE', 19, 'complete');
        };

        $source = new GovernmentAnnualReportSource($port, pageLimit: 1);
        $genId = '01920000-0000-7000-8000-0000000002e0';
        $generation = (new GovProjectionGeneration)->setDateFormat('Y-m-d H:i:s')->fill([
            'id' => $genId,
            'window_from' => '2026-06-30',
        ]);
        $cut = new JurisdictionAuthorityCut($genId, '9');
        $jurisdictions = [
            $schoolA => $ministry,
            $schoolB => $ministry,
        ];

        $manifest = $source->manifest($generation, $cut, $jurisdictions);
        AnnualReportProof::manifest($manifest, $generation, $cut, $jurisdictions);

        self::assertSame(2, $manifest['scope_count']);
        self::assertSame([$schoolOut], $manifest['excluded_without_jurisdiction_school_ids']);

        $bundleA = $source->snapshot($manifest, $schoolA);
        $bundleB = $source->snapshot($manifest, $schoolB);
        self::assertSame(15, $bundleA->students_total);
        self::assertSame(19, $bundleB->students_total);

        $receipt = $source->reconcile($manifest, $manifest['output_digest'], 2);
        AnnualReportProof::receipt($receipt, $manifest, $manifest['output_digest'], 2);

        $source->assertCurrent($manifest);
        $port->mutateSchoolInFlight($schoolB, 'contingent_counts', 'UPDATE', 20);
        try {
            $source->assertCurrent($manifest);
            self::fail('Post-seal mutation must revoke source session.');
        } catch (LogicException $e) {
            self::assertStringContainsString('revoked', $e->getMessage());
        }

        $source->release($manifest, $receipt);
    }

    public function test_source_session_fails_closed_on_roster_mismatch_and_coverage_gap(): void
    {
        $port = new SyntheticGovernmentReportingSourceSessionPort;
        $schoolA = '01920000-0000-7000-8000-0000000002f1';
        $schoolMissing = '01920000-0000-7000-8000-0000000002f2';
        $ministry = '01920000-0000-7000-8000-0000000002f3';
        $port->seedSchool($schoolA, '2026-06-30', 12, 4, 'partial');

        $source = new GovernmentAnnualReportSource($port, pageLimit: 1);
        $genId = '01920000-0000-7000-8000-0000000002f4';
        $generation = (new GovProjectionGeneration)->setDateFormat('Y-m-d H:i:s')->fill([
            'id' => $genId,
            'window_from' => '2026-06-30',
        ]);
        $cut = new JurisdictionAuthorityCut($genId, '10');

        try {
            $source->manifest($generation, $cut, [$schoolA => $ministry, $schoolMissing => $ministry]);
            self::fail('Missing school in roster must fail closed with roster_mismatch.');
        } catch (LogicException $e) {
            self::assertStringContainsString('roster_mismatch', $e->getMessage());
        }

        try {
            $source->manifest($generation, $cut, [$schoolA => $ministry]);
            self::fail('Incomplete coverage must fail closed with coverage_gap.');
        } catch (LogicException $e) {
            self::assertStringContainsString('coverage_gap', $e->getMessage());
        }
    }
}
