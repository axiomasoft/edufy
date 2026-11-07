<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Government\Application\Ports\Identity\MinistryAuthorization;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Government\Domain\Reporting\AnnualReportHeadPublication;
use Government\Domain\Reporting\AnnualReportSource;
use Government\Domain\Reporting\GovernmentAnnualReportSource;
use Government\Domain\Reporting\Services\ContingentSnapshotBuilder;
use Government\Domain\Reporting\Services\ContingentSnapshotExporter;
use Government\Tests\Fixtures\ExportSettings;
use Government\Tests\Support\SyntheticGovernmentReportingSourceSessionPort;
use LogicException;

/**
 * Authoritative school facts consumption in Government on guarded PG16:
 * provenance preservation, weakest-completeness rule, reconciled persistence gate,
 * and export preflight closure when any source dataset is incomplete.
 */
final class AuthoritativeSchoolFactsTest extends ServiceTestCase
{
    private string $actor;

    private string $ministry;

    private string $school = '01920000-0000-7000-8000-000000000681';

    public string $reportCompleteness = 'complete';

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
        app(TenantContext::class)->runFor(
            new TenantKey('school', $this->school),
            fn () => app(ChangeSchoolJurisdiction::class)->execute($this->school, $this->ministry, $this->actor, '2025-01-01'),
        );
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_diagnostic_preparation_preserves_weakest_completeness_and_blocks_unreconciled_persistence(): void
    {
        $test = $this;
        $this->app->instance(GovernmentSchoolFacts::class, new class($test) implements GovernmentSchoolFacts
        {
            public function __construct(private AuthoritativeSchoolFactsTest $test) {}

            public function dailyFacts(string $schoolId, string $day): array
            {
                return [];
            }

            public function academicYearOn(string $schoolId, string $date): ?array
            {
                return ['id' => '01920000-0000-7000-8000-0000000005a1', 'name' => '2025/2026', 'starts_on' => '2025-09-01'];
            }

            public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array
            {
                return $this->contingentCountsWithMeta($schoolId, $snapshotDate, $yearStart)['facts'];
            }

            public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
            {
                return $this->reportCountsWithMeta($schoolId, $academicYearId, $snapshotDate, $yearStart)['facts'];
            }

            public function contingentCountsWithMeta(string $schoolId, string $snapshotDate, string $yearStart): array
            {
                return [
                    'facts' => [
                        'students_total' => 25,
                        'students_by_grade' => ['9' => 25],
                        'admissions_count' => 3,
                        'withdrawals_count' => 1,
                        'graduates_count' => 24,
                        'staff_total' => 8,
                    ],
                    'meta' => [
                        'completeness' => 'complete',
                        'revision' => 'sha256:'.str_repeat('a', 64),
                        'as_of' => '2026-06-30T00:00:00.000+00:00',
                        'computed_at' => '2026-07-01T00:00:00.000+00:00',
                        'generation' => 1,
                    ],
                ];
            }

            public function reportCountsWithMeta(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
            {
                return [
                    'facts' => [
                        'certificates_issued_count' => 24,
                        'certificates_with_honors_count' => 6,
                        'staff_by_category' => [],
                        'gia_participants_count' => 25,
                        'gia_passed_count' => 24,
                    ],
                    'meta' => [
                        'completeness' => $this->test->reportCompleteness,
                        'revision' => 'sha256:'.str_repeat('b', 64),
                        'as_of' => '2026-06-30T00:00:00.000+00:00',
                        'computed_at' => '2026-07-01T00:00:00.000+00:00',
                        'generation' => 1,
                    ],
                ];
            }
        });

        $complete = app(TenantContext::class)->runFor(
            new TenantKey('school', $this->school),
            fn () => app(ContingentSnapshotBuilder::class)->prepareAnnual($this->school, '2026-06-30'),
        );
        $this->assertSame('complete', $complete->completeness);

        $this->reportCompleteness = 'partial';
        $partial = app(TenantContext::class)->runFor(
            new TenantKey('school', $this->school),
            fn () => app(ContingentSnapshotBuilder::class)->prepareAnnual($this->school, '2026-06-30'),
        );
        $this->assertSame('partial', $partial->completeness);

        try {
            app(ContingentSnapshotBuilder::class)->storePreparedAnnual($complete);
            $this->fail('Standalone storePreparedAnnual without reconciled generation must fail.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('reconciled', $e->getMessage());
        }
    }

    public function test_reconciled_publication_persists_provenance_and_exporter_rejects_tampered_incomplete_provenance(): void
    {
        $port = new SyntheticGovernmentReportingSourceSessionPort;
        $port->seedSchool($this->school, '2026-06-30', 30, 10, 'complete');
        $this->app->instance(AnnualReportSource::class, new GovernmentAnnualReportSource($port));

        $coordinator = app(AnnualReportHeadPublication::class);
        $coordinator->runToCompletion('auth-facts-pub', '2026-06-30');

        $rows = $coordinator->exportPublishedRows($this->school, $this->actor, $this->ministry);
        $this->assertCount(1, $rows);
        $this->assertSame(30, $rows[0]['students_total']);
        $this->assertSame('complete', $rows[0]['completeness']);
        $this->assertSame('complete', $rows[0]['source_provenance']['contingent_counts']['completeness']);
        $this->assertSame('complete', $rows[0]['source_provenance']['report_counts']['completeness']);

        // If a retained row has incomplete source_provenance, ContingentSnapshotExporter blocks disclosure.
        $stored = app(TenantContext::class)->runFor(
            new TenantKey('school', $this->school),
            fn () => GovSchoolContingentSnapshot::query()->where('gov_school_contingent_snapshots.school_id', $this->school)->sole(),
        );
        $tamperedProvenance = $stored->source_provenance;
        $tamperedProvenance['report_counts']['completeness'] = 'partial';
        $legacy = app(TenantContext::class)->runFor(
            new TenantKey('school', $this->school),
            function () use ($stored, $tamperedProvenance): GovSchoolContingentSnapshot {
                $row = $stored->replicate()->fill([
                    'snapshot_date' => '2026-07-01',
                    'source_provenance' => $tamperedProvenance,
                ]);
                $row->save();

                return $row;
            },
        );

        try {
            app(ContingentSnapshotExporter::class)->exportPackage($this->school, $this->actor, $this->ministry, [$legacy->id]);
            $this->fail('Exporter must reject any row without published reconciled complete basis.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('unavailable', $e->getMessage());
        }
    }
}
