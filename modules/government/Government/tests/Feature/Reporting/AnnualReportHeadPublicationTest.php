<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Government\Application\Ports\Identity\MinistryAuthorization;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovAnnualMember;
use Government\Domain\Models\GovAnnualStaging;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Government\Domain\Reporting\AnnualReportHeadPublication;
use Government\Domain\Reporting\AnnualReportSource;
use Government\Domain\Reporting\GovernmentAnnualReportSource;
use Government\Domain\Reporting\UnavailableAnnualReportSource;
use Government\Tests\Fixtures\ExportSettings;
use Government\Tests\Support\SyntheticGovernmentReportingSourceSessionPort;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * D5 annual head publication on guarded PG16:
 * default fail-closed source, private staging, reconcile receipt custody, bounded official inserts,
 * identical basis preservation, conflicting basis block, jurisdiction cut fencing, and export preflight.
 */
final class AnnualReportHeadPublicationTest extends ServiceTestCase
{
    private string $actor;

    private string $ministry;

    private string $schoolA = '01920000-0000-7000-8000-000000000511';

    private string $schoolB = '01920000-0000-7000-8000-000000000512';

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->ministry = Ministry::factory()->create()->id;
        $this->app->instance(SettingsPort::class, new ExportSettings);
        $this->app->instance(MinistryAuthorization::class, new class implements MinistryAuthorization
        {
            public function grants(string $userId, string $panelId, string $permission): bool
            {
                return true;
            }

            public function isPlatformAdmin(string $userId): bool
            {
                return false;
            }

            public function withinContext(string $userId, string $panelId, string $type, string $id, callable $operation): mixed
            {
                return $operation();
            }
        });
        foreach ([$this->schoolA, $this->schoolB] as $schoolId) {
            $this->inSchool($schoolId, fn () => app(ChangeSchoolJurisdiction::class)
                ->execute($schoolId, $this->ministry, $this->actor, '2025-01-01'));
        }
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_default_production_annual_report_source_fails_closed_before_staging_or_head_publication(): void
    {
        $this->assertInstanceOf(UnavailableAnnualReportSource::class, app(AnnualReportSource::class));
        $coordinator = app(AnnualReportHeadPublication::class);
        $generation = $coordinator->admit('default-fail-closed', '2026-06-30');

        try {
            $coordinator->advanceStep($generation->id);
            $this->fail('Default production source must fail closed when M4/M5/M6/M8 are unattached.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('M4/M5/M6/M8', $e->getMessage());
        }

        $this->assertNull($coordinator->headGenerationId('2026-06-30'));
        $this->assertSame(0, $this->officialCount());
    }

    public function test_step_by_step_staging_reconciliation_bounded_official_inserts_atomic_head_and_export_preflight(): void
    {
        $port = new SyntheticGovernmentReportingSourceSessionPort;
        $port->seedSchool($this->schoolA, '2026-06-30', 18, 6, 'complete');
        $port->seedSchool($this->schoolB, '2026-06-30', 22, 8, 'complete');
        $this->app->instance(AnnualReportSource::class, new GovernmentAnnualReportSource($port, pageLimit: 1));

        $coordinator = app(AnnualReportHeadPublication::class);
        $gen = $coordinator->admit('head-pub-1', '2026-06-30');

        // Step 1: manifest sealed
        $this->assertSame(0, $coordinator->advanceStep($gen->id));
        $this->assertNull($coordinator->headGenerationId('2026-06-30'));
        $this->assertSame(0, $this->stagedCount());

        // Step 2 & 3: stage schoolA and schoolB privately
        $this->assertSame(1, $coordinator->advanceStep($gen->id));
        $this->assertSame(1, $this->stagedCount());
        $this->assertSame(0, $this->officialCount());
        $this->assertSame(1, $coordinator->advanceStep($gen->id));
        $this->assertSame(2, $this->stagedCount());
        $this->assertSame(0, $this->officialCount());

        // Step 4: reconcile with producer receipt -> phase = official
        $this->assertSame(0, $coordinator->advanceStep($gen->id));
        $this->assertSame('official', DB::table('gov_annual_runs')->where('generation_id', $gen->id)->value('phase'));
        $this->assertNotNull(DB::table('gov_annual_runs')->where('generation_id', $gen->id)->value('receipt'));

        // Step 5: first official school row inserted; isolated official row is custody, NOT a published report!
        $this->assertSame(1, $coordinator->advanceStep($gen->id));
        $this->assertSame(1, $this->officialCount());
        $this->assertNull($coordinator->headGenerationId('2026-06-30'));
        try {
            $coordinator->exportPublishedRows($this->schoolA, $this->actor, $this->ministry);
            $this->fail('Isolated official row before head publication must not be exportable.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('unavailable', $e->getMessage());
        }

        // Step 6: second official school row inserted; head is still null until finalize!
        $this->assertSame(1, $coordinator->advanceStep($gen->id));
        $this->assertSame(2, $this->officialCount());
        $this->assertNull($coordinator->headGenerationId('2026-06-30'));

        // Step 7: atomic finalize switches gov_annual_publications head to gen->id
        $this->assertSame(0, $coordinator->advanceStep($gen->id));
        $this->assertSame($gen->id, $coordinator->headGenerationId('2026-06-30'));
        $this->assertSame('complete', $gen->refresh()->status);
        $this->assertSame(2, $this->memberCount($gen->id));

        // Step 8: idempotent producer session release
        $coordinator->advanceStep($gen->id);
        $headState = $coordinator->headRunState('2026-06-30');
        $this->assertNotNull($headState);
        $this->assertTrue($headState['released']);

        // Export succeeds while producer receipt is valid
        $exported = $coordinator->exportPublishedRows($this->schoolA, $this->actor, $this->ministry);
        $this->assertCount(1, $exported);
        $this->assertSame(18, $exported[0]['students_total']);

        // Post-publication mutation on producer revokes receipt and blocks export disclosure!
        $port->mutateSchoolInFlight($this->schoolA, 'contingent_counts', 'UPDATE', 99);
        try {
            $coordinator->exportPublishedRows($this->schoolA, $this->actor, $this->ministry);
            $this->fail('Export must fail closed when producer receipt is revoked after publication.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('unavailable', $e->getMessage());
        }
    }

    public function test_identical_basis_preserves_first_snapshot_and_conflicting_basis_blocks_publication(): void
    {
        $port = new SyntheticGovernmentReportingSourceSessionPort;
        $port->seedSchool($this->schoolA, '2026-06-30', 18, 6, 'complete');
        $port->seedSchool($this->schoolB, '2026-06-30', 22, 8, 'complete');
        $this->app->instance(AnnualReportSource::class, new GovernmentAnnualReportSource($port));

        $coordinator = app(AnnualReportHeadPublication::class);
        $firstGen = $coordinator->runToCompletion('head-first', '2026-06-30');
        $this->assertSame($firstGen->id, $coordinator->headGenerationId('2026-06-30'));

        $firstSnapshot = $this->inSchool(
            $this->schoolA,
            fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->schoolA)->sole()->getAttributes(),
        );

        // Identical basis in a new generation preserves original snapshot row ID and submitted_at, and switches head cleanly.
        $secondGen = $coordinator->runToCompletion('head-identical', '2026-06-30');
        $this->assertSame($secondGen->id, $coordinator->headGenerationId('2026-06-30'));
        $secondSnapshot = $this->inSchool(
            $this->schoolA,
            fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->schoolA)->sole()->getAttributes(),
        );
        $this->assertSame($firstSnapshot, $secondSnapshot);

        // Conflicting basis for the same (school, snapshot_date) blocks with official_basis_conflict and keeps head on secondGen.
        $portConflict = new SyntheticGovernmentReportingSourceSessionPort;
        $portConflict->seedSchool($this->schoolA, '2026-06-30', 99, 6, 'complete');
        $portConflict->seedSchool($this->schoolB, '2026-06-30', 22, 8, 'complete');
        $this->app->instance(AnnualReportSource::class, new GovernmentAnnualReportSource($portConflict));

        try {
            $coordinator->runToCompletion('head-conflict', '2026-06-30');
            $this->fail('Conflicting official basis for same school and date must block.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('official_basis_conflict', $e->getMessage());
        }
        $this->assertSame($secondGen->id, $coordinator->headGenerationId('2026-06-30'));
    }

    public function test_jurisdiction_authority_drift_aborts_fenced_step_without_publishing_head(): void
    {
        $portDrift = new SyntheticGovernmentReportingSourceSessionPort;
        $portDrift->seedSchool($this->schoolA, '2026-07-31', 18, 6, 'complete');
        $portDrift->seedSchool($this->schoolB, '2026-07-31', 22, 8, 'complete');
        $this->app->instance(AnnualReportSource::class, new GovernmentAnnualReportSource($portDrift));

        $coordinator = app(AnnualReportHeadPublication::class);
        $driftGen = $coordinator->admit('head-drift', '2026-07-31');
        $coordinator->advanceStep($driftGen->id); // captures J0 and manifest
        $otherMinistry = Ministry::factory()->create()->id;
        $this->inSchool($this->schoolB, fn () => app(ChangeSchoolJurisdiction::class)
            ->execute($this->schoolB, $otherMinistry, $this->actor, '2026-07-01'));

        try {
            $coordinator->advanceStep($driftGen->id);
            $this->fail('Jurisdiction authority drift (J1 != J0) must abort annual staging/publication.');
        } catch (LogicException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
        $this->assertNull($coordinator->headGenerationId('2026-07-31'));
    }

    private function inSchool(string $schoolId, \Closure $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), $operation);
    }

    private function stagedCount(): int
    {
        return array_sum(array_map(
            fn (string $s): int => $this->inSchool($s, fn () => GovAnnualStaging::query()->where('gov_annual_staging.school_id', $s)->count()),
            [$this->schoolA, $this->schoolB],
        ));
    }

    private function officialCount(): int
    {
        return array_sum(array_map(
            fn (string $s): int => $this->inSchool($s, fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $s)->count()),
            [$this->schoolA, $this->schoolB],
        ));
    }

    private function memberCount(string $generationId): int
    {
        return array_sum(array_map(
            fn (string $s): int => $this->inSchool($s, fn () => GovAnnualMember::query()->where('generation_id', $generationId)->where('gov_annual_members.school_id', $s)->count()),
            [$this->schoolA, $this->schoolB],
        ));
    }
}
