<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Application\Ports\School\SchoolAttestationCountsReader;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Government\Domain\Reporting\Services\ContingentSnapshotBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * C2.2 items 1 and 3: the annual snapshot is built from school aggregates only and keeps the school provenance; its
 * completeness is the weakest source, never reconstructed. No school table is read.
 */
final class ContingentProvenanceTest extends ServiceTestCase
{
    public string $reportCompleteness = 'complete';

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_snapshot_keeps_school_provenance_and_weakest_completeness(): void
    {
        [$school, $ministry] = $this->world();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $complete = $this->build($school, '2026-06-30');
        $this->reportCompleteness = 'partial';
        $partial = $this->build($school, '2026-07-31');
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame([$ministry, 'complete', 12, 3], [$complete->ministry_id, $complete->completeness, $complete->students_total, $complete->gia_participants_count]);
        $this->assertSame('partial', $partial->completeness);
        $this->assertSame(['contingent_counts', 'report_counts'], array_keys($partial->source_provenance));
        $this->assertSame('sha256:'.str_repeat('b', 64), $partial->source_provenance['report_counts']['revision']);
        foreach ($queries as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\b(from|join|into|update)\s+"?(org_schools"|journal_|students"|enrollments|class_)/i', $sql, 'no school table may be read');
        }
    }

    /** @return array{string, string} */
    private function world(): array
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $school = (string) Str::uuid7();
        $actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        $ministry = Ministry::factory()->create()->id;
        app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(ChangeSchoolJurisdiction::class)
            ->execute(schoolId: $school, newMinistryId: $ministry, actorId: $actor, effectiveFrom: '2025-01-01'));
        $settings = $this->createMock(SettingsPort::class);
        $settings->method('resolve')->willReturnCallback(fn (string $key): ?string => $key === 'gov.contingent_wave_rollout_date' ? '2025-09-01' : null);
        $this->app->instance(SettingsPort::class, $settings);
        $attestation = $this->createMock(SchoolAttestationCountsReader::class);
        $attestation->method('counts')->willReturn(['gia_participants_count' => 3, 'gia_passed_count' => 3]);
        $this->app->instance(SchoolAttestationCountsReader::class, $attestation);
        $test = $this;
        $this->app->instance(GovernmentSchoolFacts::class, new class($test) implements GovernmentSchoolFacts
        {
            public function __construct(private ContingentProvenanceTest $test) {}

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
                return ['facts' => ['students_total' => 12, 'students_by_grade' => ['1' => 12], 'admissions_count' => 1, 'withdrawals_count' => 0,
                    'graduates_count' => 0, 'staff_total' => 4], 'meta' => $this->meta('complete', 'a')];
            }

            public function reportCountsWithMeta(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
            {
                return ['facts' => ['certificates_issued_count' => 0, 'certificates_with_honors_count' => 0, 'staff_by_category' => []],
                    'meta' => $this->meta($this->test->reportCompleteness, 'b')];
            }

            /** @return array{completeness: string, revision: string, as_of: string, computed_at: string, generation: int} */
            private function meta(string $completeness, string $hash): array
            {
                return ['completeness' => $completeness, 'revision' => 'sha256:'.str_repeat($hash, 64), 'as_of' => '2026-06-30T00:00:00.000+00:00',
                    'computed_at' => '2026-07-01T00:00:00.000+00:00', 'generation' => 1];
            }
        });

        return [$school, $ministry];
    }

    private function build(string $school, string $date): GovSchoolContingentSnapshot
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(ContingentSnapshotBuilder::class)->buildAnnual(schoolId: $school, snapshotDate: $date));
    }
}
