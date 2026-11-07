<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Reporting;

use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Government\Application\Ports\Identity\MinistryAuthorization;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Government\Domain\Models\Ministry;
use Government\Domain\Reporting\AnnualReportSource;
use Government\Domain\Reporting\Schema\PayloadSchemaValidator;
use Government\Domain\Reporting\Services\ContingentSnapshotBuilder;
use Government\Domain\Reporting\Services\ContingentSnapshotExporter;
use Government\Domain\Showcase\GovColumnAllowlist;
use Government\Domain\Showcase\GovContingentColumnAllowlist;
use Government\Tests\Fixtures\SyntheticAnnualSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Opis\JsonSchema\Validator;

/**
 * The annual snapshot is built from school aggregates only and keeps the school provenance; its
 * completeness is the weakest source, never reconstructed. No school table is read.
 */
final class ContingentProvenanceTest extends ServiceTestCase
{
    public string $reportCompleteness = 'complete';

    public string $exportFormat = 'json';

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

    /** Replaces legacy ContingentSnapshotTest a/f: one snapshot per school and date; the first submission time is kept. */
    public function test_build_is_idempotent_and_keeps_snapshot_date_apart_from_submission(): void
    {
        [$school, $ministry] = $this->world();
        $build = fn (string $at): GovSchoolContingentSnapshot => app(TenantContext::class)->runFor(new TenantKey('school', $school),
            fn () => app(ContingentSnapshotBuilder::class)->prepareAnnual(schoolId: $school, snapshotDate: '2026-06-30', submittedAt: new DateTimeImmutable($at), ministryId: $ministry));
        SyntheticAnnualSource::publish([$school => $build('2026-07-01T12:00:00Z')], 'synthetic-first');
        $read = fn () => app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => GovSchoolContingentSnapshot::query()
            ->where('gov_school_contingent_snapshots.school_id', $school)->sole());
        $first = $read();
        SyntheticAnnualSource::publish([$school => $build('2026-07-10T12:00:00Z')], 'synthetic-replay');
        $second = $read();

        $this->assertSame($first->id, $second->id);
        $this->assertSame('2026-06-30', $second->snapshot_date->toDateString());
        $this->assertSame('2026-07-01', $second->submitted_at?->format('Y-m-d'));
        $this->assertSame(1, app(TenantContext::class)->runFor(new TenantKey('school', $school), fn (): int => GovSchoolContingentSnapshot::query()
            ->where((new GovSchoolContingentSnapshot)->qualifyColumn('school_id'), $school)->count()));
    }

    /** Replaces legacy ContingentSnapshotTest b/c and its negative ritual: the payload schema is closed and has no PII. */
    public function test_payload_schema_rejects_extra_properties_and_pii(): void
    {
        $strict = app(PayloadSchemaValidator::class);
        foreach ([['unexpected_field' => 1], ['student_full_name' => 'Иванов Иван']] as $payload) {
            try {
                $strict->assertValid($payload);
                $this->fail('payload must be rejected: '.json_encode($payload, JSON_UNESCAPED_UNICODE));
            } catch (InvalidArgumentException) {
            }
        }
        $schema = (string) file_get_contents(dirname((string) (new \ReflectionClass(PayloadSchemaValidator::class))->getFileName()).'/contingent_payload.schema.json');
        $this->assertStringContainsString('"additionalProperties": false', $schema);
        $loose = PayloadSchemaValidator::fromSchemaJson(schemaJson: str_replace('"additionalProperties": false', '"additionalProperties": true', $schema), validator: new Validator);
        $loose->assertValid(['unexpected_field' => 1]);
        $this->expectException(InvalidArgumentException::class);
        $loose->assertValid(['student_full_name' => 'Иванов']);
    }

    /** Standalone/backfill/unknown rows never become a complete published form; current source status fences disclosure. */
    public function test_export_skips_backfill_and_is_closed_while_a_period_is_incomplete(): void
    {
        [$school, $ministry] = $this->world();
        $official = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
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
        SyntheticAnnualSource::publish([$school => $this->build($school, '2026-06-30')]);
        $complete = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => GovSchoolContingentSnapshot::query()
            ->where('gov_school_contingent_snapshots.school_id', $school)->sole());
        app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => $complete->replicate()
            ->fill(['snapshot_date' => '2026-05-31', 'is_backfill' => true])->save());
        $exporter = app(ContingentSnapshotExporter::class);

        $rows = $exporter->exportRows(schoolId: $school, officialUserId: $official, ministryId: $ministry);
        $this->assertCount(1, $rows);
        $this->assertSame('complete', $rows[0]['completeness']);
        $this->assertEquals($complete->source_provenance, $rows[0]['source_provenance']);
        $this->assertNotSame('', $exporter->exportDocument(schoolId: $school, officialUserId: $official, ministryId: $ministry));
        $document = json_decode($exporter->exportDocument($school, $official, $ministry), true, flags: JSON_THROW_ON_ERROR);
        $this->assertEquals($complete->source_provenance, $document[0]['source_provenance']);
        $this->exportFormat = 'csv';
        $csv = $exporter->exportDocument($school, $official, $ministry);
        $this->assertStringContainsString('source_provenance', strtok($csv, "\n"));
        $this->assertStringContainsString($complete->source_provenance['report_counts']['revision'], $csv);
        $this->exportFormat = 'json';

        // Retained legacy rows cannot be promoted by a complete aggregate flag or by selecting their IDs.
        $day = 1;
        foreach (['contingent_counts', 'report_counts'] as $source) {
            foreach (['partial', 'missing', 'unknown', null] as $completeness) {
                $provenance = $complete->source_provenance;
                $provenance[$source]['completeness'] = $completeness;
                $date = sprintf('2026-07-%02d', $day++);
                $legacy = app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($complete, $provenance, $date) {
                    $row = $complete->replicate()->fill(['snapshot_date' => $date, 'source_provenance' => $provenance]);
                    $row->save();

                    return $row;
                });
                try {
                    $exporter->exportPackage($school, $official, $ministry, [$legacy->id]);
                    $this->fail('An unknown official basis was disclosed.');
                } catch (\LogicException $e) {
                    $this->assertStringContainsString('unavailable', $e->getMessage());
                }
            }
        }
        $this->assertCount(1, $exporter->exportRows($school, $official, $ministry));
        app(AnnualReportSource::class)->available = false;
        $this->expectException(\LogicException::class);
        $exporter->exportDocument(schoolId: $school, officialUserId: $official, ministryId: $ministry);
    }

    public function test_diagnostic_preparation_cannot_bypass_reconciled_official_persistence(): void
    {
        [$school] = $this->world();
        $prepared = $this->build($school, '2026-06-30');
        $this->assertFalse($prepared->exists);
        foreach ([fn () => app(ContingentSnapshotBuilder::class)->buildAnnual($school, '2026-06-30'),
            fn () => app(ContingentSnapshotBuilder::class)->storePreparedAnnual($prepared)] as $persist) {
            try {
                $persist();
                $this->fail('Standalone official persistence accepted.');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('reconciled', $e->getMessage());
            }
        }
        $this->assertSame(0, app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => GovSchoolContingentSnapshot::query()
            ->where('gov_school_contingent_snapshots.school_id', $school)->count()));
    }

    /** Replaces legacy Inv82NoPiiTest (columns): every column of both vitrine tables, source provenance columns included, is allowlisted. */
    public function test_vitrine_tables_expose_only_allowlisted_columns(): void
    {
        $this->world();
        $stats = Schema::getColumnListing((new GovMinistrySchoolStatsDaily)->getTable());
        $contingent = Schema::getColumnListing((new GovSchoolContingentSnapshot)->getTable());
        $this->assertContains('generation_id', $stats);
        $this->assertContains('source_provenance', $contingent);
        foreach ($stats as $column) {
            GovColumnAllowlist::assertAllowed(column: $column);
        }
        foreach ($contingent as $column) {
            GovContingentColumnAllowlist::assertAllowed(column: $column);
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
        $settings->method('resolve')->willReturnCallback(fn (string $key): ?string => match ($key) {
            'gov.contingent_wave_rollout_date' => '2025-09-01',
            'gov.contingent_export_format' => $this->exportFormat,
            default => null,
        });
        $this->app->instance(SettingsPort::class, $settings);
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
                return ['facts' => ['certificates_issued_count' => 0, 'certificates_with_honors_count' => 0, 'staff_by_category' => [],
                    'gia_participants_count' => 3, 'gia_passed_count' => 3],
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
        return app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(ContingentSnapshotBuilder::class)->prepareAnnual(schoolId: $school, snapshotDate: $date));
    }
}
