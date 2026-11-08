<?php

declare(strict_types=1);

namespace Analytics\Tests\Unit\Government;

use Analytics\Domain\Government\CellSuppression;
use Analytics\Infrastructure\Government\AuthoritativeSchoolFactsService;
use Analytics\Infrastructure\Unavailable\Domain\UnavailableAuthoritativeSchoolFactsAuthority;
use Analytics\Tests\Support\SyntheticAuthoritativeSchoolFactsAuthority;
use LogicException;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Contracts\ReportingCaptureCut;

final class AuthoritativeSchoolFactsTest extends TestCase
{
    public function test_default_production_authority_port_fails_closed_until_m4_m8_contracts_are_attached(): void
    {
        $unavailable = new UnavailableAuthoritativeSchoolFactsAuthority;
        $cut = new ReportingCaptureCut('01920000-0000-7000-8000-000000000001', '1');

        foreach ([
            fn () => $unavailable->assertConsumerAuthorized('government', 'government.reporting.source_session', []),
            fn () => $unavailable->openingBaselineDate('01920000-0000-7000-8000-000000000002', 'contingent_counts'),
            fn () => $unavailable->periodClosure('01920000-0000-7000-8000-000000000002', 'contingent_counts', '2026-06-30', '2026-06-30', $cut),
            fn () => $unavailable->registrationHash(),
        ] as $call) {
            try {
                $call();
                self::fail('Expected UnavailableAuthoritativeSchoolFactsAuthority to fail closed.');
            } catch (LogicException $e) {
                self::assertStringContainsString('M4/M5/M6/M8', $e->getMessage());
            }
        }
        self::assertFalse($unavailable->isSynthetic());
    }

    public function test_synthetic_authority_tracks_opening_baselines_period_closures_and_revocations(): void
    {
        $authority = new SyntheticAuthoritativeSchoolFactsAuthority;
        $schoolId = '01920000-0000-7000-8000-000000000010';
        $cut = new ReportingCaptureCut('01920000-0000-7000-8000-000000000001', '15');

        self::assertTrue($authority->isSynthetic());
        self::assertNull($authority->openingBaselineDate($schoolId, 'contingent_counts'));

        $authority->setSchoolOpeningBaseline($schoolId, '2025-09-01');
        self::assertSame('2025-09-01', $authority->openingBaselineDate($schoolId, 'contingent_counts'));

        $unclosed = $authority->periodClosure($schoolId, 'contingent_counts', '2026-06-30', '2026-06-30', $cut);
        self::assertSame('partial', $unclosed['completeness']);
        self::assertSame(['period_not_closed'], $unclosed['gaps']);

        $authority->closeAllAnnualPeriods($schoolId, '2026-06-30', $cut);
        $closed = $authority->periodClosure($schoolId, 'contingent_counts', '2026-06-30', '2026-06-30', $cut);
        self::assertSame('complete', $closed['completeness']);
        self::assertSame('15', $closed['closed_at_cursor']);

        $authority->revokePeriod($schoolId, 'contingent_counts', '2026-06-30', '2026-06-30');
        $revoked = $authority->periodClosure($schoolId, 'contingent_counts', '2026-06-30', '2026-06-30', $cut);
        self::assertSame('partial', $revoked['completeness']);
        self::assertSame(['explicit_closure_revoked'], $revoked['gaps']);
    }

    public function test_canonical_digest_and_cell_suppression_invariants_hold(): void
    {
        self::assertSame(
            AuthoritativeSchoolFactsService::digest(['b' => 2, 'a' => ['y' => 1, 'x' => 0]]),
            AuthoritativeSchoolFactsService::digest(['a' => ['x' => 0, 'y' => 1], 'b' => 2]),
        );

        $suppressed = CellSuppression::apply(22, [
            'class-small' => 2,
            'class-big' => 20,
        ], 5);

        self::assertSame(22, $suppressed['total']);
        self::assertSame(['class-big' => null, 'class-small' => null], $suppressed['segments']);
        self::assertFalse($suppressed['rates_suppressed']);
        self::assertSame(['segment:class-big', 'segment:class-small'], $suppressed['cells']);
    }
}
