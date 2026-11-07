<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Government\Domain\Reporting\AnnualReportHeadPublication;
use Government\Domain\Reporting\AnnualReportSource;
use Government\Domain\Reporting\GovernmentAnnualReportSource;
use Government\Domain\Reporting\GovernmentReportingSourceSessionPort;
use Government\Domain\Reporting\UnavailableGovernmentReportingSourceSessionPort;
use Government\Tests\Support\SyntheticGovernmentReportingSourceSessionPort;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * H03 multi-page Source Sessions v2 consumer verification on guarded PG16:
 * default fail-closed port, multi-page catch-up of in-flight changes in (H0, H1],
 * jurisdiction intersection, roster_mismatch, coverage_gap, digest_mismatch, and transaction guard.
 */
final class GovernmentAnnualReportSourceTest extends ServiceTestCase
{
    private string $actor;

    private string $ministry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->ministry = Ministry::factory()->create()->id;
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_default_source_session_port_is_unavailable_and_fails_closed(): void
    {
        $this->assertInstanceOf(
            UnavailableGovernmentReportingSourceSessionPort::class,
            app(GovernmentReportingSourceSessionPort::class),
        );

        $school = '01920000-0000-7000-8000-000000000601';
        $this->assignJurisdiction($school, '2025-01-01');
        $this->app->instance(AnnualReportSource::class, app(GovernmentAnnualReportSource::class));

        $coordinator = app(AnnualReportHeadPublication::class);
        $gen = $coordinator->admit('src-unavailable', '2026-06-30');

        try {
            $coordinator->advanceStep($gen->id);
            $this->fail('Default source session port must fail closed.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('M4/M5/M6/M8/M9', $e->getMessage());
        }
    }

    public function test_multi_page_source_session_catches_up_smaller_uuid_inserted_before_seal_and_intersects_jurisdiction(): void
    {
        $schoolA = '01920000-0000-7000-8000-000000000610';
        $schoolB = '01920000-0000-7000-8000-000000000620';
        $schoolNoJurisdiction = '01920000-0000-7000-8000-000000000630';

        $this->assignJurisdiction($schoolA, '2025-01-01');
        $this->assignJurisdiction($schoolB, '2025-01-01');

        $port = new SyntheticGovernmentReportingSourceSessionPort;
        // At H0 only schoolB and schoolNoJurisdiction exist; schoolA (< schoolB) is inserted during (H0, H1] before seal.
        $port->seedSchool($schoolB, '2026-06-30', 14, 5, 'complete');
        $port->seedSchool($schoolNoJurisdiction, '2026-06-30', 9, 3, 'complete');
        $port->beforeSeal = static function (SyntheticGovernmentReportingSourceSessionPort $p) use ($schoolA, $schoolB): void {
            $p->mutateSchoolInFlight($schoolA, 'contingent_counts', 'INSERT', 21, 'complete');
            $p->mutateSchoolInFlight($schoolB, 'contingent_counts', 'UPDATE', 17, 'complete');
        };

        $this->app->instance(AnnualReportSource::class, new GovernmentAnnualReportSource($port, pageLimit: 1));
        $coordinator = app(AnnualReportHeadPublication::class);
        $gen = $coordinator->runToCompletion('src-catchup', '2026-06-30');

        $headState = $coordinator->headRunState('2026-06-30');
        $this->assertNotNull($headState);
        $this->assertSame($gen->id, $headState['generation_id']);
        $this->assertTrue($headState['released']);
        $this->assertSame([$schoolNoJurisdiction], $headState['manifest']['excluded_without_jurisdiction_school_ids']);
        $this->assertSame(2, $headState['manifest']['scope_count']);

        $snapA = app(TenantContext::class)->runFor(
            new TenantKey('school', $schoolA),
            fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $schoolA)->sole(),
        );
        $snapB = app(TenantContext::class)->runFor(
            new TenantKey('school', $schoolB),
            fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $schoolB)->sole(),
        );
        $this->assertSame(21, $snapA->students_total);
        $this->assertSame(17, $snapB->students_total);
    }

    public function test_source_session_blocks_on_roster_mismatch_coverage_gap_digest_mismatch_and_sql_transaction(): void
    {
        $schoolA = '01920000-0000-7000-8000-000000000641';
        $this->assignJurisdiction($schoolA, '2025-01-01');
        $coordinator = app(AnnualReportHeadPublication::class);
        $gen = $coordinator->admit('src-negative-matrix', '2026-06-30');

        // 1. roster_mismatch: schoolA is in Government jurisdiction but absent from School roster at H1
        $portMissing = new SyntheticGovernmentReportingSourceSessionPort;
        $this->app->instance(AnnualReportSource::class, new GovernmentAnnualReportSource($portMissing, pageLimit: 1));
        try {
            $coordinator->advanceStep($gen->id);
            $this->fail('Absent school in School roster must fail closed with roster_mismatch.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('roster_mismatch', $e->getMessage());
        }

        // 2. coverage_gap: schoolA is partial at H1
        $portPartial = new SyntheticGovernmentReportingSourceSessionPort;
        $portPartial->seedSchool($schoolA, '2026-06-30', 15, 5, 'partial');
        $this->app->instance(AnnualReportSource::class, new GovernmentAnnualReportSource($portPartial, pageLimit: 1));
        try {
            $coordinator->advanceStep($gen->id);
            $this->fail('Partial school coverage must fail closed with coverage_gap.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('coverage_gap', $e->getMessage());
        }

        // 3. digest_mismatch: producer sealed cut digest mismatches paged rows
        $portCorrupt = new SyntheticGovernmentReportingSourceSessionPort;
        $portCorrupt->seedSchool($schoolA, '2026-06-30', 15, 5, 'complete');
        $portCorrupt->corruptSealedDigest = true;
        $this->app->instance(AnnualReportSource::class, new GovernmentAnnualReportSource($portCorrupt, pageLimit: 1));
        try {
            $coordinator->advanceStep($gen->id);
            $this->fail('Sealed digest mismatch must fail closed with digest_mismatch.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('digest_mismatch', $e->getMessage());
        }

        // 4. SQL transaction guard: calling source session inside DB::transaction must throw
        try {
            DB::transaction(function () use ($portCorrupt): void {
                $portCorrupt->open('tx-violation', '01920000-0000-7000-8000-000000000649', []);
            });
            $this->fail('Source session IO inside a SQL transaction must fail.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('transaction', strtolower($e->getMessage()));
        }
    }

    private function assignJurisdiction(string $schoolId, string $effectiveFrom): void
    {
        app(TenantContext::class)->runFor(
            new TenantKey('school', $schoolId),
            fn () => app(ChangeSchoolJurisdiction::class)->execute($schoolId, $this->ministry, $this->actor, $effectiveFrom),
        );
    }
}
