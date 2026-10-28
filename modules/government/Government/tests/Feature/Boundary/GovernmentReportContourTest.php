<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Boundary;

use Composer\Autoload\ClassLoader;
use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Government\Application\Ports\Platform\LifecycleSchoolDirectory;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Application\Ports\School\SchoolAttestationCountsReader;
use Government\Application\Reporting\SchoolFactsBackfill;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovSchoolFactBackfill;
use Government\Domain\Models\GovSchoolFactInput;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\SchoolMinistryHistory;
use Government\Domain\Reporting\Services\ContingentSnapshotBuilder;
use Government\Domain\Showcase\IncrementalWindow;
use Government\Domain\Showcase\Jobs\RebuildMinistryStatsDailyJob;
use Government\Domain\Showcase\Services\AggregateSuppressor;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Government\Domain\Showcase\Services\MinistryDashboardBuilder;
use Government\GovernmentServiceProvider;
use Government\Infrastructure\Clients\School\HttpGovernmentSchoolFacts;
use Government\Infrastructure\Messaging\SchoolFactsConsumer;
use Government\Infrastructure\SchoolFacts\DeliveredGovernmentSchoolFacts;
use Government\Infrastructure\SchoolFacts\LocalGovernmentSchoolFacts;
use Government\Infrastructure\SchoolFacts\SchoolFactInputs;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;

/** Government-local inputs and report selection; School HTTP responses use its contract double. */
final class GovernmentReportContourTest extends ServiceTestCase
{
    private const string SCHOOL = '01920000-0000-7000-8000-0000000008a1';

    private const string OTHER = '01920000-0000-7000-8000-0000000008a2';

    private const string YEAR = '01920000-0000-7000-8000-0000000008b1';

    private const string DAY = '2026-10-10';

    private ?DoubleServer $double = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        $this->double?->stop();
        parent::tearDown();
    }

    public function test_delivery_is_idempotent_and_local_reads_keep_the_full_envelope(): void
    {
        $result = $this->factsEnvelope();
        $event = $this->event($result);
        $this->school(function () use ($result, $event): void {
            self::assertSame('applied', app(SchoolFactsConsumer::class)->handle($event));
            self::assertSame('duplicate', app(SchoolFactsConsumer::class)->handle($event));
            self::assertSame('unchanged', app(SchoolFactsConsumer::class)->handle($this->event($result)));
            self::assertInstanceOf(LocalGovernmentSchoolFacts::class, app(LocalGovernmentSchoolFacts::class));
            self::assertEquals([...$result['facts'], 'source_provenance' => $result['meta']], app(LocalGovernmentSchoolFacts::class)->dailyFacts(self::SCHOOL, self::DAY));
            self::assertSame(1, GovSchoolFactInput::query()->where('gov_school_fact_inputs.school_id', self::SCHOOL)->count());
        });
        self::assertSame(2, DB::table('carrier_inbox')->where('consumer_key', SchoolFactsConsumer::CONSUMER_KEY)->count());
    }

    public function test_newer_full_and_empty_inputs_replace_maps_and_older_deliveries_stay_stale(): void
    {
        $this->school(function (): void {
            $result = $this->factsEnvelope();
            $result['facts']['students_active_by_class'] = [self::YEAR => 20];
            $this->deliver($result);
            $empty = $this->factsEnvelope(generation: 3);
            $empty['facts'] = ['attendance_rate' => null, 'avg_mark' => null, 'students_active_count' => 0,
                'students_active_by_class' => [], 'classes_count' => 0, 'staff_active_count' => 0];
            $this->deliver($empty);
            self::assertSame('stale', $this->deliver($this->factsEnvelope(generation: 2)));
            $facts = app(LocalGovernmentSchoolFacts::class)->dailyFacts(self::SCHOOL, self::DAY);
            self::assertSame([], $facts['students_active_by_class']);
            self::assertSame(0, $facts['students_active_count']);
            self::assertNull($facts['attendance_rate']);
            self::assertSame(3, $facts['source_provenance']['generation']);
            $raw = GovSchoolFactInput::query()->where('gov_school_fact_inputs.school_id', self::SCHOOL)->sole();
            self::assertInstanceOf(\stdClass::class, json_decode($raw->result)->facts->students_active_by_class);
        });
    }

    public function test_equal_generation_uses_computed_time_and_same_version_conflicts_roll_back_receipt(): void
    {
        $this->school(function (): void {
            $first = $this->factsEnvelope();
            $this->deliver($first);
            $later = $first;
            $later['meta']['computed_at'] = '2026-10-12T10:00:00.000+00:00';
            $later['meta']['completeness'] = 'complete';
            $this->deliver($later);
            self::assertSame('stale', $this->deliver($first));
            $conflict = $later;
            $conflict['facts']['staff_active_count'] = 99;
            $event = $this->event($conflict);
            try {
                app(SchoolFactsConsumer::class)->handle($event);
                self::fail('Same source version must not accept contradictory facts.');
            } catch (LogicException $error) {
                self::assertStringContainsString('Conflicting', $error->getMessage());
            }
            self::assertFalse(DB::table('carrier_inbox')->where('event_id', $event->eventId)->exists());
            self::assertSame(4, app(LocalGovernmentSchoolFacts::class)->dailyFacts(self::SCHOOL, self::DAY)['staff_active_count']);
        });
    }

    public function test_receipt_and_projection_roll_back_with_the_delivery_transaction(): void
    {
        $event = $this->event($this->factsEnvelope());
        $this->school(function () use ($event): void {
            try {
                DB::transaction(function () use ($event): void {
                    app(SchoolFactsConsumer::class)->handle($event);
                    throw new LogicException('abort delivery');
                });
            } catch (LogicException $error) {
                self::assertSame('abort delivery', $error->getMessage());
            }
            self::assertFalse(DB::table('carrier_inbox')->where('event_id', $event->eventId)->exists());
            self::assertSame(0, GovSchoolFactInput::query()->where('gov_school_fact_inputs.school_id', self::SCHOOL)->count());
            self::assertSame('applied', app(SchoolFactsConsumer::class)->handle($event));
        });
    }

    public function test_tenant_payload_and_schema_mismatches_have_no_effects(): void
    {
        $invalid = $this->factsEnvelope();
        $invalid['facts']['student_name'] = 'forbidden';
        $wrongSchool = $this->factsEnvelope();
        $wrongSchool['meta']['school_id'] = self::OTHER;
        $wrongPeriod = $this->factsEnvelope();
        $wrongPeriod['meta']['period']['to'] = '2026-10-11';
        $this->school(function () use ($invalid, $wrongSchool, $wrongPeriod): void {
            foreach ([$invalid, $wrongSchool, $wrongPeriod] as $result) {
                try {
                    $this->deliver($result);
                    self::fail('Invalid delivery must be rejected.');
                } catch (LogicException) {
                }
            }
            self::assertSame(0, GovSchoolFactInput::query()->where('gov_school_fact_inputs.school_id', self::SCHOOL)->count());
        });
        try {
            app(TenantContext::class)->runFor(new TenantKey('school', self::OTHER), fn () => $this->deliver($this->factsEnvelope()));
            self::fail('A different tenant must be rejected.');
        } catch (LogicException) {
        }
        self::assertSame(0, DB::table('carrier_inbox')->where('consumer_key', SchoolFactsConsumer::CONSUMER_KEY)->count());
    }

    public function test_annual_variants_preserve_provenance_and_null_year_is_authoritative(): void
    {
        $this->school(function (): void {
            foreach (['academic_year', 'contingent_counts', 'report_counts'] as $form) {
                $this->deliver($this->factsEnvelope($form));
            }
            $reader = app(LocalGovernmentSchoolFacts::class);
            self::assertSame(self::YEAR, $reader->academicYearOn(self::SCHOOL, self::DAY)['id']);
            self::assertSame(0, $reader->contingentCounts(self::SCHOOL, self::DAY, '2026-09-01')['students_total']);
            self::assertSame([], $reader->contingentCountsWithMeta(self::SCHOOL, self::DAY, '2026-09-01')['facts']['students_by_grade']);
            $report = $reader->reportCountsWithMeta(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01');
            self::assertEquals($this->factsEnvelope('report_counts')['meta'], $report['meta']);
            self::assertEquals(['qualification_category' => [], 'education_level' => []], $report['facts']['staff_by_category']);
            $year = $this->factsEnvelope('academic_year', 2);
            $year['facts'] = null;
            $year['meta']['completeness'] = 'missing';
            $this->deliver($year);
            self::assertNull($reader->academicYearOn(self::SCHOOL, self::DAY));
            $this->expectException(LogicException::class);
            $reader->reportCounts(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01');
        });
    }

    public function test_absent_input_does_not_invent_a_zero_or_fall_back_to_http(): void
    {
        $this->school(function (): void {
            $this->expectException(CapabilityUnavailable::class);
            $this->expectExceptionMessage('local_facts_missing');
            app(LocalGovernmentSchoolFacts::class)->dailyFacts(self::SCHOOL, self::DAY);
        });
    }

    public function test_backfill_failure_resumes_the_persisted_request_and_never_regresses_live_facts(): void
    {
        $backfill = $this->backfill();
        $request = ['school_id' => self::SCHOOL, 'form' => 'daily_dashboard', 'day' => self::DAY, 'min_cell' => 5];
        $this->double->plan(['school.facts.read' => ['scenario' => 'unavailable']]);
        $this->school(function () use ($backfill, $request): void {
            try {
                $backfill->run($request);
                self::fail('Owner outage must leave the intent resumable.');
            } catch (CapabilityUnavailable) {
            }
            $intent = GovSchoolFactBackfill::query()->where('gov_school_fact_backfills.school_id', self::SCHOOL)->sole();
            self::assertNull($intent->completed_at);
            $live = $this->factsEnvelope(generation: 10);
            $live = $this->withSourceCoverage($live);
            $this->deliver($live);
            $this->double->plan(['school.facts.read' => ['scenario' => 'success', 'data' => ['result' => app(SchoolFactInputs::class)->validate($this->factsEnvelope())]]]);
            self::assertSame('stale', $backfill->run(array_reverse($request, true)));
            $complete = GovSchoolFactBackfill::query()->where('gov_school_fact_backfills.school_id', self::SCHOOL)->sole();
            self::assertSame($intent->operation_id, $complete->operation_id);
            self::assertNotNull($complete->completed_at);
            $this->double->stop();
            self::assertSame('complete', $backfill->run($request), 'completed requests do not need the owner');
            self::assertSame(10, app(LocalGovernmentSchoolFacts::class)->dailyFacts(self::SCHOOL, self::DAY)['source_provenance']['generation']);
        });
    }

    public function test_wrong_backfill_response_keeps_checkpoint_pending_and_command_resumes(): void
    {
        $this->app->instance(SchoolFactsBackfill::class, $this->backfill());
        $wrong = $this->factsEnvelope();
        $wrong['meta']['period'] = ['from' => '2026-10-09', 'to' => '2026-10-09'];
        $this->double->plan(['school.facts.read' => ['scenario' => 'success', 'data' => ['result' => $this->school(fn () => app(SchoolFactInputs::class)->validate($wrong))]]]);
        $options = ['--school' => self::SCHOOL, '--from' => self::DAY, '--to' => self::DAY];
        $this->artisan('government:facts:backfill', $options)->assertFailed();
        $this->school(function (): void {
            self::assertNull(GovSchoolFactBackfill::query()->where('gov_school_fact_backfills.school_id', self::SCHOOL)->sole()->completed_at);
            self::assertSame(0, GovSchoolFactInput::query()->where('gov_school_fact_inputs.school_id', self::SCHOOL)->count());
        });
        $complete = $this->factsEnvelope();
        $complete = $this->withSourceCoverage($complete);
        $this->double->plan(['school.facts.read' => ['scenario' => 'success', 'data' => ['result' => $this->school(fn () => app(SchoolFactInputs::class)->validate($complete))]]]);
        $this->artisan('government:facts:backfill', $options)->assertSuccessful();
        $this->double->stop();
        $this->artisan('government:facts:backfill', $options)->assertSuccessful();
        $this->artisan('government:facts:backfill', [...$options, '--from' => '2026-02-31'])->assertFailed();
        $this->school(fn () => self::assertSame(1, GovSchoolFactBackfill::query()->where('gov_school_fact_backfills.school_id', self::SCHOOL)->count()));
    }

    public function test_populated_migration_rollback_refuses_custody_loss(): void
    {
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_28_000000_create_gov_school_fact_inputs.php';
        $this->school(fn () => $this->deliver($this->factsEnvelope()));
        try {
            $migration->down();
            self::fail('Populated projection rollback must refuse data loss.');
        } catch (QueryException) {
        }
        self::assertTrue(Schema::hasTable('gov_school_fact_inputs'));
        self::assertTrue(Schema::hasTable('gov_school_fact_backfills'));
        $this->school(fn () => self::assertSame(4, app(LocalGovernmentSchoolFacts::class)->dailyFacts(self::SCHOOL, self::DAY)['staff_active_count']));
    }

    public function test_empty_migration_rollback_and_reapply_are_safe(): void
    {
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_28_000000_create_gov_school_fact_inputs.php';
        $migration->down();
        self::assertFalse(Schema::hasTable('gov_school_fact_inputs'));
        $migration->up();
        self::assertTrue(Schema::hasTable('gov_school_fact_inputs'));
    }

    public function test_report_reader_uses_delivered_inputs_and_keeps_the_legacy_adapter(): void
    {
        self::assertInstanceOf(DeliveredGovernmentSchoolFacts::class, app(GovernmentSchoolFacts::class));
        self::assertInstanceOf(HttpGovernmentSchoolFacts::class, app(HttpGovernmentSchoolFacts::class));
        self::assertInstanceOf(LocalGovernmentSchoolFacts::class, app(LocalGovernmentSchoolFacts::class));
    }

    public function test_partial_backfill_is_resumable_until_complete_inputs_arrive(): void
    {
        $backfill = $this->backfill();
        $request = ['school_id' => self::SCHOOL, 'form' => 'daily_dashboard', 'day' => self::DAY, 'min_cell' => 5];
        $this->school(function () use ($backfill, $request): void {
            $partial = app(SchoolFactInputs::class)->validate($this->factsEnvelope());
            $this->double->plan(['school.facts.read' => ['scenario' => 'success', 'data' => ['result' => $partial]]]);
            self::assertSame('partial', $backfill->run($request));
            $intent = GovSchoolFactBackfill::query()->where('gov_school_fact_backfills.school_id', self::SCHOOL)->sole();
            self::assertNull($intent->completed_at);
            $complete = $this->factsEnvelope(generation: 2);
            $complete = $this->withSourceCoverage($complete);
            $this->double->plan(['school.facts.read' => ['scenario' => 'success', 'data' => ['result' => app(SchoolFactInputs::class)->validate($complete)]]]);
            self::assertSame('applied', $backfill->run($request));
            $finished = GovSchoolFactBackfill::query()->where('gov_school_fact_backfills.school_id', self::SCHOOL)->sole();
            self::assertSame($intent->operation_id, $finished->operation_id);
            self::assertNotNull($finished->completed_at);
        });
    }

    public function test_backfill_batches_validate_limits_and_cursors_without_resolving_owner_io_in_dry_run(): void
    {
        $this->app->bind(SchoolFactsBackfill::class, static fn () => throw new LogicException('Dry run resolved owner IO.'));
        $options = ['--school' => self::SCHOOL, '--form' => 'academic_year', '--from' => '2024-01-01',
            '--to' => '2024-12-31', '--dry-run' => true];
        self::assertSame(0, Artisan::call('government:facts:backfill', $options));
        $output = Artisan::output();
        self::assertSame(31, substr_count($output, '"school_id"'));
        self::assertStringContainsString('Next batch: --after=2024-01-31', $output);
        self::assertSame(0, Artisan::call('government:facts:backfill', $options + ['--after' => '2024-01-31', '--limit' => 2]));
        $output = Artisan::output();
        self::assertSame(2, substr_count($output, '"school_id"'));
        self::assertStringContainsString('"date":"2024-02-01"', $output);
        self::assertStringContainsString('"date":"2024-02-02"', $output);
        self::assertStringContainsString('Next batch: --after=2024-02-02', $output);
        self::assertSame(0, Artisan::call('government:facts:backfill', $options + ['--after' => '2024-12-31']));
        self::assertSame('', trim(Artisan::output()));
        foreach ([['--limit' => 0], ['--limit' => 367], ['--limit' => '1.5'], ['--limit' => 'invalid'],
            ['--after' => '2023-12-31'], ['--after' => '2025-01-01'], ['--after' => '2024-02-30']] as $invalid) {
            self::assertSame(1, Artisan::call('government:facts:backfill', $options + $invalid));
        }
        $this->school(fn () => self::assertSame(0, GovSchoolFactBackfill::query()->count()));
    }

    public function test_backfill_reopens_a_completed_checkpoint_for_newer_partial_or_insufficiently_suppressed_inputs(): void
    {
        $backfill = $this->backfill();
        $request = ['school_id' => self::SCHOOL, 'form' => 'daily_dashboard', 'day' => self::DAY, 'min_cell' => 5];
        $this->school(function () use ($backfill, $request): void {
            $complete = $this->factsEnvelope();
            $complete = $this->withSourceCoverage($complete);
            $this->double->plan(['school.facts.read' => ['scenario' => 'success', 'data' => ['result' => app(SchoolFactInputs::class)->validate($complete)]]]);
            self::assertSame('applied', $backfill->run($request));
            $intent = GovSchoolFactBackfill::query()->sole();
            self::assertNotNull($intent->completed_at);
            $partial = $this->factsEnvelope(generation: 2);
            $this->deliver($partial);
            $this->double->plan(['school.facts.read' => ['scenario' => 'success', 'data' => ['result' => app(SchoolFactInputs::class)->validate($partial)]]]);
            self::assertSame('partial', $backfill->run($request));
            self::assertNull(GovSchoolFactBackfill::query()->sole()->completed_at);

            $complete['meta']['generation'] = 3;
            $this->double->plan(['school.facts.read' => ['scenario' => 'success', 'data' => ['result' => app(SchoolFactInputs::class)->validate($complete)]]]);
            self::assertSame('applied', $backfill->run($request));
            $weaker = $complete;
            $weaker['meta']['generation'] = 4;
            $weaker['meta']['suppression']['min_cell'] = 3;
            $this->deliver($weaker);
            // A stale answer cannot finish this request using a newer, less suppressed local variant.
            self::assertSame('partial', $backfill->run($request));
            $pending = GovSchoolFactBackfill::query()->sole();
            self::assertNull($pending->completed_at);
            self::assertSame($intent->operation_id, $pending->operation_id);
            self::assertSame(4, app(SchoolFactInputs::class)->read(self::SCHOOL, 'daily_dashboard', self::DAY, self::DAY)['meta']['generation']);
        });
    }

    public function test_failed_refresh_keeps_the_original_request_retryable_and_preserves_owner_facts(): void
    {
        $backfill = $this->backfill();
        $request = ['school_id' => self::SCHOOL, 'form' => 'daily_dashboard', 'day' => self::DAY, 'min_cell' => 5];
        $this->school(function () use ($backfill, $request): void {
            $complete = $this->factsEnvelope();
            $complete = $this->withSourceCoverage($complete);
            $complete = app(SchoolFactInputs::class)->validate($complete);
            $this->double->plan(['school.facts.read' => ['scenario' => 'success', 'data' => ['result' => $complete]]]);
            self::assertSame('applied', $backfill->run($request));
            $intent = GovSchoolFactBackfill::query()->sole();
            $this->double->plan(['school.facts.read' => ['scenario' => 'unavailable']]);
            try {
                $backfill->run($request, refresh: true);
                self::fail('Owner outage must leave the refreshed intent pending.');
            } catch (CapabilityUnavailable) {
            }
            self::assertNull(GovSchoolFactBackfill::query()->sole()->completed_at);
            self::assertEquals($complete, app(SchoolFactInputs::class)->read(self::SCHOOL, 'daily_dashboard', self::DAY, self::DAY));
            $this->double->plan(['school.facts.read' => ['scenario' => 'success', 'data' => ['result' => $complete]]]);
            self::assertSame('unchanged', $backfill->run($request));
            $finished = GovSchoolFactBackfill::query()->sole();
            self::assertSame($intent->operation_id, $finished->operation_id);
            self::assertNotNull($finished->completed_at);
        });
    }

    public function test_bound_reader_uses_complete_local_forms_without_http_and_rejects_wrong_year(): void
    {
        $this->app->bind(HttpGovernmentSchoolFacts::class, fn () => throw new LogicException('Unexpected School HTTP'));
        $settings = $this->createMock(SettingsPort::class);
        $settings->method('resolve')->willReturn(5);
        $this->app->instance(SettingsPort::class, $settings);
        $this->school(function (): void {
            foreach (['daily_dashboard', 'academic_year', 'contingent_counts', 'report_counts'] as $form) {
                $result = $this->factsEnvelope($form);
                $result = $this->withSourceCoverage($result);
                $this->deliver($result);
            }
            $reader = app(GovernmentSchoolFacts::class);
            self::assertSame(4, $reader->dailyFacts(self::SCHOOL, self::DAY)['staff_active_count']);
            self::assertSame(self::YEAR, $reader->academicYearOn(self::SCHOOL, self::DAY)['id']);
            self::assertSame(0, $reader->contingentCounts(self::SCHOOL, self::DAY, '2026-09-01')['students_total']);
            self::assertSame('complete', $reader->contingentCountsWithMeta(self::SCHOOL, self::DAY, '2026-09-01')['meta']['completeness']);
            self::assertSame(0, $reader->reportCounts(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01')['certificates_issued_count']);
            self::assertSame('complete', $reader->reportCountsWithMeta(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01')['meta']['completeness']);
            $this->expectExceptionMessage('Report facts do not belong to the requested academic year.');
            $reader->reportCounts(self::SCHOOL, self::OTHER, self::DAY, '2026-09-01');
        });
    }

    public function test_bound_reader_falls_back_for_missing_partial_or_insufficiently_suppressed_inputs(): void
    {
        $fallback = $this->createMock(GovernmentSchoolFacts::class);
        $fallback->expects(self::exactly(4))->method('dailyFacts')->with(self::SCHOOL, self::DAY)->willReturn(['fallback' => true]);
        $this->school(function () use ($fallback): void {
            $reader = new DeliveredGovernmentSchoolFacts(app(SchoolFactInputs::class), app(LocalGovernmentSchoolFacts::class), fn () => $fallback, fn () => 7);
            self::assertTrue($reader->dailyFacts(self::SCHOOL, self::DAY)['fallback']);
            $this->deliver($this->factsEnvelope());
            self::assertTrue($reader->dailyFacts(self::SCHOOL, self::DAY)['fallback']);
            $missing = $this->factsEnvelope(generation: 2);
            $missing['meta']['completeness'] = 'missing';
            $this->deliver($missing);
            self::assertTrue($reader->dailyFacts(self::SCHOOL, self::DAY)['fallback']);
            $complete = $this->factsEnvelope(generation: 3);
            $complete = $this->withSourceCoverage($complete);
            $this->deliver($complete);
            self::assertTrue($reader->dailyFacts(self::SCHOOL, self::DAY)['fallback']);
            $this->expectException(LogicException::class);
            $reader->dailyFacts(self::OTHER, self::DAY);
        });
    }

    public function test_existing_report_builders_accept_local_inputs_without_school_facts_io(): void
    {
        $this->school(function (): void {
            foreach (['daily_dashboard', 'academic_year', 'contingent_counts', 'report_counts'] as $form) {
                $this->deliver($this->factsEnvelope($form));
            }
            CanonicalReferenceDouble::accept();
            $ministry = Ministry::factory()->federal()->create()->id;
            SchoolMinistryHistory::factory()->create(['school_id' => self::SCHOOL, 'ministry_id' => $ministry, 'valid_from' => '2026-09-01']);
            $jurisdiction = app(JurisdictionFilter::class);
            $settings = $this->createMock(SettingsPort::class);
            $settings->method('resolve')->willReturnCallback(static fn (string $key) => $key === 'gov.aggregate_suppression_k' ? 5 : '2025-09-01');
            $local = app(LocalGovernmentSchoolFacts::class);
            $daily = new MinistryDashboardBuilder(jurisdiction: $jurisdiction,
                suppressor: new AggregateSuppressor(settings: $settings), schoolFacts: $local);
            $row = $daily->buildRow($ministry, self::SCHOOL, new DateTimeImmutable(self::DAY));
            self::assertSame(4, $row['staff_active_count']);
            self::assertEquals($this->factsEnvelope()['meta'], $row['source_provenance']);
            $attestation = $this->createMock(SchoolAttestationCountsReader::class);
            $attestation->method('counts')->willReturn(['gia_participants_count' => 0, 'gia_passed_count' => 0]);
            $annual = new ContingentSnapshotBuilder(jurisdiction: $jurisdiction, settings: $settings, attestation: $attestation, schoolFacts: $local);
            $snapshot = $annual->prepareAnnual(self::SCHOOL, self::DAY);
            self::assertSame(0, $snapshot->students_total);
            self::assertSame('partial', $snapshot->completeness);
            self::assertEquals($this->factsEnvelope('report_counts')['meta'], $snapshot->source_provenance['report_counts']);
            $complete = $this->factsEnvelope(generation: 2);
            $complete = $this->withSourceCoverage($complete);
            $this->deliver($complete);
            $directory = $this->createMock(LifecycleSchoolDirectory::class);
            $directory->method('schoolIds')->willReturn([self::SCHOOL]);
            $job = new RebuildMinistryStatsDailyJob(schools: $directory, builder: $daily, jurisdiction: $jurisdiction);
            self::assertSame(1, $job->run(new DateTimeImmutable('2026-10-12T03:00:00Z'),
                IncrementalWindow::backfill(new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY))));
            $stored = GovMinistrySchoolStatsDaily::query()->where('gov_ministry_school_stats_daily.school_id', self::SCHOOL)->sole();
            self::assertEquals($complete['meta'], $stored->source_provenance);
        });
    }

    public function test_daily_local_selection_requires_each_source_to_prove_the_exact_school_period_and_revision(): void
    {
        $fallback = $this->createMock(GovernmentSchoolFacts::class);
        $fallback->method('dailyFacts')->willReturn(['fallback' => true]);
        $this->school(function () use ($fallback): void {
            $reader = new DeliveredGovernmentSchoolFacts(app(SchoolFactInputs::class), app(LocalGovernmentSchoolFacts::class), fn () => $fallback, fn () => 5);
            $complete = $this->withSourceCoverage($this->factsEnvelope());
            $unproven = $complete;
            unset($unproven['meta']['source_coverage']);
            $invalid = [$unproven];
            $unknownFreshness = $complete;
            $unknownFreshness['meta']['as_of'] = null;
            $invalid[] = $unknownFreshness;
            $unknownGeneration = $complete;
            $unknownGeneration['meta']['generation'] = 0;
            array_unshift($invalid, $unknownGeneration);
            foreach (['journal', 'contingent', 'school_org'] as $source) {
                $missing = $complete;
                unset($missing['meta']['source_coverage'][$source]);
                $invalid[] = $missing;
                foreach (['completeness' => 'partial', 'school_id' => self::OTHER,
                    'period' => ['from' => '2026-10-09', 'to' => self::DAY],
                    'facts_revision' => 'sha256:'.str_repeat('b', 64)] as $field => $value) {
                    $wrong = $complete;
                    $wrong['meta']['source_coverage'][$source][$field] = $value;
                    $invalid[] = $wrong;
                }
            }
            foreach ($invalid as $i => $result) {
                $result['meta']['computed_at'] = (new DateTimeImmutable('2026-10-12T09:00:00Z'))->modify('+'.$i.' seconds')->format(DATE_ATOM);
                $this->deliver($result);
                self::assertTrue($reader->dailyFacts(self::SCHOOL, self::DAY)['fallback']);
            }
            $complete['meta']['generation'] = count($invalid) + 1;
            $this->deliver($complete);
            self::assertSame(4, $reader->dailyFacts(self::SCHOOL, self::DAY)['staff_active_count']);
        });
    }

    public function test_contingent_selection_requires_both_sources_and_never_reuses_a_daily_or_narrower_proof(): void
    {
        $fallback = $this->createMock(GovernmentSchoolFacts::class);
        $fallback->method('contingentCountsWithMeta')->willReturn(['facts' => ['fallback' => true], 'meta' => []]);
        $this->school(function () use ($fallback): void {
            $reader = new DeliveredGovernmentSchoolFacts(app(SchoolFactInputs::class), app(LocalGovernmentSchoolFacts::class), fn () => $fallback, fn () => 5);
            $complete = $this->withSourceCoverage($this->factsEnvelope('contingent_counts'));
            $invalid = [];
            foreach (['contingent', 'school_org'] as $source) {
                $missing = $complete;
                unset($missing['meta']['source_coverage'][$source]);
                $invalid[] = $missing;
                foreach (['completeness' => 'missing', 'school_id' => self::OTHER,
                    'period' => ['from' => self::DAY, 'to' => self::DAY],
                    'facts_revision' => 'sha256:'.str_repeat('b', 64)] as $field => $value) {
                    $wrong = $complete;
                    $wrong['meta']['source_coverage'][$source][$field] = $value;
                    $invalid[] = $wrong;
                }
            }
            foreach ($invalid as $i => $result) {
                $result['meta']['generation'] = $i + 1;
                $this->deliver($result);
                self::assertTrue($reader->contingentCounts(self::SCHOOL, self::DAY, '2026-09-01')['fallback']);
            }
            $complete['meta']['generation'] = count($invalid) + 1;
            $this->deliver($complete);
            self::assertSame(0, $reader->contingentCounts(self::SCHOOL, self::DAY, '2026-09-01')['students_total']);
        });
    }

    public function test_unproven_complete_backfill_keeps_its_checkpoint_pending(): void
    {
        $backfill = $this->backfill();
        $this->school(function () use ($backfill): void {
            $unproven = $this->factsEnvelope();
            $unproven['meta']['completeness'] = 'complete';
            $this->double->plan(['school.facts.read' => ['scenario' => 'success', 'data' => ['result' => app(SchoolFactInputs::class)->validate($unproven)]]]);
            self::assertSame('partial', $backfill->run(['school_id' => self::SCHOOL, 'form' => 'daily_dashboard', 'day' => self::DAY, 'min_cell' => 5]));
            self::assertNull(GovSchoolFactBackfill::query()->sole()->completed_at);
        });
    }

    public function test_source_coverage_wire_schema_requires_bounded_revisioned_source_proofs(): void
    {
        $this->school(function (): void {
            $complete = $this->withSourceCoverage($this->factsEnvelope());
            foreach (['source_revision', 'facts_revision', 'school_id', 'period'] as $field) {
                $invalid = $complete;
                unset($invalid['meta']['source_coverage']['journal'][$field]);
                try {
                    app(SchoolFactInputs::class)->validate($invalid);
                    self::fail('Unbound source proof must fail wire validation.');
                } catch (LogicException $error) {
                    self::assertSame('Invalid school facts envelope.', $error->getMessage());
                }
            }
        });
    }

    public function test_offline_only_provider_reads_complete_forms_and_preserves_suppression_and_year_binding(): void
    {
        $reader = $this->offlineFacts();
        $this->school(function () use ($reader): void {
            foreach (['daily_dashboard', 'academic_year', 'contingent_counts', 'report_counts'] as $form) {
                $this->deliver($this->withSourceCoverage($this->factsEnvelope($form)));
            }
            $daily = $reader->dailyFacts(self::SCHOOL, self::DAY);
            self::assertNull($daily['students_active_count']);
            self::assertNull($daily['students_active_by_class'][self::YEAR]);
            self::assertEquals($this->withSourceCoverage($this->factsEnvelope())['meta'], $daily['source_provenance']);
            self::assertSame(self::YEAR, $reader->academicYearOn(self::SCHOOL, self::DAY)['id']);
            self::assertSame(0, $reader->contingentCounts(self::SCHOOL, self::DAY, '2026-09-01')['students_total']);
            self::assertEquals($this->withSourceCoverage($this->factsEnvelope('contingent_counts')),
                $reader->contingentCountsWithMeta(self::SCHOOL, self::DAY, '2026-09-01'));
            self::assertSame(0, $reader->reportCounts(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01')['certificates_issued_count']);
            self::assertEquals($this->withSourceCoverage($this->factsEnvelope('report_counts')),
                $reader->reportCountsWithMeta(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01'));
            $this->expectExceptionMessage('Report facts do not belong to the requested academic year.');
            $reader->reportCounts(self::SCHOOL, self::OTHER, self::DAY, '2026-09-01');
        });
    }

    public function test_offline_only_provider_rejects_absent_partial_and_missing_forms_without_http(): void
    {
        $reader = $this->offlineFacts();
        $this->school(function () use ($reader): void {
            foreach ([null, 'partial', 'missing'] as $i => $completeness) {
                if ($completeness !== null) {
                    foreach (['daily_dashboard', 'academic_year', 'contingent_counts', 'report_counts'] as $form) {
                        $result = $this->factsEnvelope($form, generation: $i);
                        $result['meta']['completeness'] = $completeness;
                        $this->deliver($result);
                    }
                }
                foreach ($this->schoolFactReads($reader) as $read) {
                    $this->assertOfflineUnavailable($read, $completeness === null ? 'local_facts_missing' : 'local_facts_incomplete');
                }
            }
            // A complete report cannot authorize an incomplete academic-year dependency.
            $this->deliver($this->withSourceCoverage($this->factsEnvelope('report_counts', generation: 3)));
            $this->assertOfflineUnavailable(fn () => $reader->reportCounts(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01'));
            $year = $this->withSourceCoverage($this->factsEnvelope('academic_year', generation: 3));
            $year['facts'] = null;
            $this->deliver($year);
            self::assertNull($reader->academicYearOn(self::SCHOOL, self::DAY));
            $this->expectExceptionMessage('Report facts do not belong to the requested academic year.');
            $reader->reportCountsWithMeta(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01');
        });
    }

    public function test_offline_only_provider_keeps_source_proof_generation_and_suppression_checks(): void
    {
        $reader = $this->offlineFacts();
        $this->school(function () use ($reader): void {
            foreach (['daily_dashboard', 'contingent_counts'] as $form) {
                $complete = $this->withSourceCoverage($this->factsEnvelope($form));
                $unknownGeneration = $complete;
                $unknownGeneration['meta']['generation'] = 0;
                $unknownFreshness = $complete;
                $unknownFreshness['meta']['as_of'] = null;
                $unproven = $complete;
                unset($unproven['meta']['source_coverage']);
                $invalid = [$unknownGeneration, $unknownFreshness, $unproven];
                foreach (array_keys($complete['meta']['source_coverage']) as $source) {
                    foreach (['completeness' => 'partial', 'school_id' => self::OTHER,
                        'period' => ['from' => '2026-09-02', 'to' => self::DAY],
                        'facts_revision' => 'sha256:'.str_repeat('b', 64)] as $field => $value) {
                        $wrong = $complete;
                        $wrong['meta']['source_coverage'][$source][$field] = $value;
                        $invalid[] = $wrong;
                    }
                }
                foreach ($invalid as $i => $result) {
                    $result['meta']['generation'] = $i;
                    $this->deliver($result);
                    $this->assertOfflineUnavailable($this->schoolFactReads($reader)[$form]);
                }
                $complete['meta']['generation'] = count($invalid);
                $this->deliver($complete);
            }
            self::assertSame(0, $reader->contingentCounts(self::SCHOOL, self::DAY, '2026-09-01')['students_total']);
            $reader = $this->offlineFacts(minCell: 7);
            $this->assertOfflineUnavailable(fn () => $reader->dailyFacts(self::SCHOOL, self::DAY));
            // A changed platform threshold can admit the same already-suppressed facts, without rewriting them.
            $reader = $this->offlineFacts(minCell: 5);
            self::assertNull($reader->dailyFacts(self::SCHOOL, self::DAY)['students_active_count']);
        });
    }

    public function test_offline_only_provider_preserves_tenant_errors_without_http(): void
    {
        $reader = $this->offlineFacts();
        $this->school(function (): void {
            foreach (['daily_dashboard', 'academic_year', 'contingent_counts', 'report_counts'] as $form) {
                $this->deliver($this->withSourceCoverage($this->factsEnvelope($form)));
            }
        });
        app(TenantContext::class)->runFor(new TenantKey('school', self::OTHER), function () use ($reader): void {
            foreach ($this->schoolFactReads($reader) as $read) {
                try {
                    $read();
                    self::fail('Offline school facts crossed the active tenant.');
                } catch (LogicException) {
                    self::addToAssertionCount(1);
                }
            }
        });
    }

    public function test_offline_only_provider_blocks_production_staging_and_other_nonlocal_environments(): void
    {
        $this->offlineFacts();
        $environment = $this->app['env'];
        try {
            foreach (['production', 'staging', 'development'] as $environmentName) {
                $this->app['env'] = $environmentName;
                foreach ([fn () => app(GovernmentSchoolFacts::class),
                    fn () => (new GovernmentServiceProvider($this->app))->register()] as $resolve) {
                    try {
                        $resolve();
                        self::fail('Offline-only facts were enabled outside local/testing.');
                    } catch (LogicException $error) {
                        self::assertSame('Government offline-only school facts require local or testing; production/staging need acceptance and complete backfill.', $error->getMessage());
                    }
                }
            }
            foreach (['local', 'testing'] as $environmentName) {
                $this->app['env'] = $environmentName;
                self::assertInstanceOf(DeliveredGovernmentSchoolFacts::class, app(GovernmentSchoolFacts::class));
            }
        } finally {
            $this->app['env'] = $environment;
        }
    }

    public function test_default_provider_keeps_school_http_fallback_and_unavailable_errors(): void
    {
        self::assertFalse(config('government.school_facts.offline_only'));
        $catalog = new ContractCatalog(dirname(__DIR__, 6).'/contracts');
        $autoload = dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'government',
            sys_get_temp_dir().'/government-default-'.bin2hex(random_bytes(6)), $autoload))->start();
        $this->app->instance(HttpGovernmentSchoolFacts::class, new HttpGovernmentSchoolFacts(
            new WireClient($catalog, $this->double->endpoint(), ['default' => 0.5]),
            fn (string $school, string $purpose) => new CallContext(CallContext::uuid(), CallContext::uuid(),
                ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => $purpose]), fn () => 5));
        $this->school(function (): void {
            $responses = $plan = [];
            foreach (['daily_dashboard' => 'daily_facts', 'academic_year' => 'academic_year_on',
                'contingent_counts' => 'contingent_counts', 'report_counts' => 'report_counts'] as $form => $operation) {
                $responses[$form] = $this->factsEnvelope($form);
                // The HTTP double decodes its plan as arrays; keep map fields nonempty through that round trip.
                if ($form === 'contingent_counts') {
                    $responses[$form]['facts']['students_by_grade'] = ['5' => 0];
                } elseif ($form === 'report_counts') {
                    $responses[$form]['facts']['staff_by_category'] = [
                        'qualification_category' => ['unknown' => 0], 'education_level' => ['unknown' => 0],
                    ];
                }
                $plan['school.government_school_facts.'.$operation] = ['scenario' => 'success',
                    'data' => ['result' => app(SchoolFactInputs::class)->validate($responses[$form])]];
            }
            $this->double->plan($plan);
            $expected = [
                'daily_dashboard' => [...$responses['daily_dashboard']['facts'], 'source_provenance' => $responses['daily_dashboard']['meta']],
                'academic_year' => $responses['academic_year']['facts'],
                'contingent_counts' => $responses['contingent_counts']['facts'], 'contingent_counts_meta' => $responses['contingent_counts'],
                'report_counts' => $responses['report_counts']['facts'], 'report_counts_meta' => $responses['report_counts'],
            ];
            $reader = app(GovernmentSchoolFacts::class);
            foreach ([null, 'partial', 'missing'] as $i => $completeness) {
                if ($completeness !== null) {
                    foreach ($responses as $result) {
                        $result['meta']['generation'] = $i;
                        $result['meta']['completeness'] = $completeness;
                        $this->deliver($result);
                    }
                }
                foreach ($this->schoolFactReads($reader) as $form => $read) {
                    self::assertEquals($expected[$form], $read());
                }
            }
            $this->double->plan(array_map(static fn () => ['scenario' => 'unavailable'], $plan));
            foreach ($this->schoolFactReads($reader) as $read) {
                try {
                    $read();
                    self::fail('Unavailable School HTTP must remain a capability error.');
                } catch (CapabilityUnavailable $error) {
                    self::assertSame('school', $error->owner);
                    self::assertStringStartsWith('government.school.government_school_facts.', $error->operation);
                }
            }
        });
    }

    public function test_offline_annual_build_uses_delivered_gia_without_resolving_school_clients(): void
    {
        $reader = $this->offlineFacts();
        $this->app->bind(SchoolAttestationCountsReader::class, static fn () => self::fail('Annual report resolved School attestation HTTP.'));
        $settings = $this->createMock(SettingsPort::class);
        $settings->method('resolve')->willReturn('2025-09-01');
        $this->school(function () use ($reader, $settings): void {
            foreach (['academic_year', 'contingent_counts', 'report_counts'] as $form) {
                $result = $this->withSourceCoverage($this->factsEnvelope($form));
                if ($form === 'report_counts') {
                    $result['facts']['gia_participants_count'] = 12;
                    $result['facts']['gia_passed_count'] = 11;
                }
                $this->deliver($result);
            }
            CanonicalReferenceDouble::accept();
            $ministry = Ministry::factory()->federal()->create()->id;
            SchoolMinistryHistory::factory()->create(['school_id' => self::SCHOOL, 'ministry_id' => $ministry, 'valid_from' => '2026-09-01']);
            $builder = new ContingentSnapshotBuilder(settings: $settings, schoolFacts: $reader);
            $snapshot = $builder->buildAnnual(self::SCHOOL, self::DAY);
            self::assertSame(12, $snapshot->gia_participants_count);
            self::assertSame(11, $snapshot->gia_passed_count);
            self::assertSame('complete', $snapshot->completeness);
            self::assertEquals($this->withSourceCoverage($this->factsEnvelope('report_counts'))['meta'], $snapshot->source_provenance['report_counts']);
            self::assertTrue($snapshot->is($builder->buildAnnual(self::SCHOOL, self::DAY)));
        });
    }

    public function test_report_selection_requires_all_bound_source_proofs_and_delivered_gia(): void
    {
        $reader = $this->offlineFacts();
        $this->school(function () use ($reader): void {
            $this->deliver($this->withSourceCoverage($this->factsEnvelope('academic_year')));
            $complete = $this->withSourceCoverage($this->factsEnvelope('report_counts'));
            $old = $complete;
            unset($old['facts']['gia_participants_count'], $old['facts']['gia_passed_count']);
            $unproven = $complete;
            unset($unproven['meta']['source_coverage']);
            $invalid = [$old, $unproven];
            foreach (['journal', 'contingent', 'school_org'] as $source) {
                $missing = $complete;
                unset($missing['meta']['source_coverage'][$source]);
                $invalid[] = $missing;
                foreach (['completeness' => 'partial', 'school_id' => self::OTHER,
                    'period' => ['from' => self::DAY, 'to' => self::DAY],
                    'facts_revision' => 'sha256:'.str_repeat('b', 64)] as $field => $value) {
                    $wrong = $complete;
                    $wrong['meta']['source_coverage'][$source][$field] = $value;
                    $invalid[] = $wrong;
                }
            }
            foreach ($invalid as $i => $result) {
                $result['meta']['generation'] = $i + 1;
                $this->deliver($result);
                $this->assertOfflineUnavailable(fn () => $reader->reportCountsWithMeta(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01'));
            }
            $complete['meta']['generation'] = count($invalid) + 1;
            $this->deliver($complete);
            self::assertSame(0, $reader->reportCounts(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01')['gia_passed_count']);
        });
    }

    public function test_report_schema_refuses_unpaired_and_negative_gia_before_inbox_custody(): void
    {
        $this->school(function (): void {
            foreach ([['gia_participants_count' => null], ['gia_passed_count' => null],
                ['gia_participants_count' => -1], ['gia_passed_count' => -1]] as $change) {
                $result = $this->factsEnvelope('report_counts');
                foreach ($change as $field => $value) {
                    if ($value === null) {
                        unset($result['facts'][$field]);
                    } else {
                        $result['facts'][$field] = $value;
                    }
                }
                try {
                    $this->deliver($result);
                    self::fail('Invalid GIA facts were accepted.');
                } catch (LogicException $error) {
                    self::assertSame('Invalid school facts envelope.', $error->getMessage());
                }
            }
        });
        self::assertSame(0, DB::table('carrier_inbox')->where('consumer_key', SchoolFactsConsumer::CONSUMER_KEY)->count());
    }

    public function test_old_report_envelopes_keep_backfill_pending_and_the_legacy_attestation_path_available(): void
    {
        $backfill = $this->backfill();
        $this->school(function () use ($backfill): void {
            $old = $this->withSourceCoverage($this->factsEnvelope('report_counts'));
            unset($old['facts']['gia_participants_count'], $old['facts']['gia_passed_count']);
            $old['facts']['staff_by_category'] = ['qualification_category' => ['unknown' => 0], 'education_level' => ['unknown' => 0]];
            $this->double->plan(['school.facts.read' => ['scenario' => 'success', 'data' => ['result' => app(SchoolFactInputs::class)->validate($old)]]]);
            self::assertSame('partial', $backfill->run(['school_id' => self::SCHOOL, 'form' => 'report_counts',
                'academic_year_id' => self::YEAR, 'year_start' => '2026-09-01', 'snapshot_date' => self::DAY]));
            self::assertNull(GovSchoolFactBackfill::query()->sole()->completed_at);
            $this->deliver($this->withSourceCoverage($this->factsEnvelope('academic_year')));
            $fallback = $this->createMock(GovernmentSchoolFacts::class);
            $fallback->expects(self::once())->method('reportCountsWithMeta')
                ->with(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01')->willReturn($old);
            $reader = new DeliveredGovernmentSchoolFacts(app(SchoolFactInputs::class), app(LocalGovernmentSchoolFacts::class), fn () => $fallback, fn () => 5);
            self::assertSame($old, $reader->reportCountsWithMeta(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01'));
        });
    }

    public function test_legacy_annual_builder_keeps_attestation_for_envelopes_without_gia(): void
    {
        $this->school(function (): void {
            foreach (['academic_year', 'contingent_counts', 'report_counts'] as $form) {
                $result = $this->factsEnvelope($form);
                if ($form === 'report_counts') {
                    unset($result['facts']['gia_participants_count'], $result['facts']['gia_passed_count']);
                }
                $this->deliver($result);
            }
            CanonicalReferenceDouble::accept();
            $ministry = Ministry::factory()->federal()->create()->id;
            SchoolMinistryHistory::factory()->create(['school_id' => self::SCHOOL, 'ministry_id' => $ministry, 'valid_from' => '2026-09-01']);
            $settings = $this->createMock(SettingsPort::class);
            $settings->method('resolve')->willReturn('2025-09-01');
            $attestation = $this->createMock(SchoolAttestationCountsReader::class);
            $attestation->expects(self::once())->method('counts')->with(self::SCHOOL, self::YEAR, '2026-09-01', self::DAY)
                ->willReturn(['gia_participants_count' => 8, 'gia_passed_count' => 6]);
            $snapshot = (new ContingentSnapshotBuilder(settings: $settings, attestation: $attestation,
                schoolFacts: app(LocalGovernmentSchoolFacts::class)))->prepareAnnual(self::SCHOOL, self::DAY);
            self::assertSame(8, $snapshot->gia_participants_count);
            self::assertSame(6, $snapshot->gia_passed_count);
            self::assertSame('partial', $snapshot->completeness);
        });
    }

    private function offlineFacts(int $minCell = 5): GovernmentSchoolFacts
    {
        config(['government.school_facts.offline_only' => true]);
        $settings = $this->createMock(SettingsPort::class);
        $settings->method('resolve')->willReturn($minCell);
        $this->app->instance(SettingsPort::class, $settings);
        $this->app->forgetInstance(AggregateSuppressor::class);
        $this->app->bind(HttpGovernmentSchoolFacts::class, static fn () => self::fail('Offline-only facts resolved School HTTP.'));

        return app(GovernmentSchoolFacts::class);
    }

    private function schoolFactReads(GovernmentSchoolFacts $reader): array
    {
        return [
            'daily_dashboard' => fn () => $reader->dailyFacts(self::SCHOOL, self::DAY),
            'academic_year' => fn () => $reader->academicYearOn(self::SCHOOL, self::DAY),
            'contingent_counts' => fn () => $reader->contingentCounts(self::SCHOOL, self::DAY, '2026-09-01'),
            'contingent_counts_meta' => fn () => $reader->contingentCountsWithMeta(self::SCHOOL, self::DAY, '2026-09-01'),
            'report_counts' => fn () => $reader->reportCounts(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01'),
            'report_counts_meta' => fn () => $reader->reportCountsWithMeta(self::SCHOOL, self::YEAR, self::DAY, '2026-09-01'),
        ];
    }

    private function assertOfflineUnavailable(callable $read, string $reason = 'local_facts_incomplete'): void
    {
        try {
            $read();
            self::fail('Offline-only facts accepted unavailable inputs.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('school', $error->owner);
            self::assertStringStartsWith('government.school.fact_inputs.', $error->operation);
            self::assertSame($reason, $error->reason);
        }
    }

    /** Test-only source attestations. Observations collected by the real sources never create these. */
    private function withSourceCoverage(array $result): array
    {
        $result['meta']['completeness'] = 'complete';
        $sources = match ($result['meta']['form']) {
            'daily_dashboard' => ['journal', 'contingent', 'school_org'],
            'contingent_counts' => ['contingent', 'school_org'],
            'report_counts' => ['journal', 'contingent', 'school_org'],
            default => [],
        };
        foreach ($sources as $source) {
            $result['meta']['source_coverage'][$source] = [
                'school_id' => self::SCHOOL, 'period' => $result['meta']['period'], 'completeness' => 'complete',
                'source_revision' => 'sha256:'.hash('sha256', 'test-only-'.$source), 'facts_revision' => $result['meta']['revision'],
            ];
        }

        return $result;
    }

    private function school(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL), $callback);
    }

    private function deliver(array $result): string
    {
        return app(SchoolFactsConsumer::class)->handle($this->event($result));
    }

    private function event(array $result): EventEnvelopeData
    {
        return new EventEnvelopeData((string) Str::uuid7(), SchoolFactsConsumer::NAME, 1, new DateTimeImmutable('2026-10-12T09:00:00Z'),
            self::SCHOOL, ['type' => 'system', 'id' => null], $result);
    }

    private function factsEnvelope(string $form = 'daily_dashboard', int $generation = 1): array
    {
        $facts = match ($form) {
            'daily_dashboard' => ['attendance_rate' => null, 'avg_mark' => null, 'students_active_count' => null,
                'students_active_by_class' => [self::YEAR => null], 'classes_count' => 1, 'staff_active_count' => 4],
            'academic_year' => ['id' => self::YEAR, 'name' => '2026/2027', 'starts_on' => '2026-09-01'],
            'contingent_counts' => ['students_total' => 0, 'students_by_grade' => [], 'admissions_count' => 0, 'withdrawals_count' => 0, 'graduates_count' => 0, 'staff_total' => 0],
            'report_counts' => ['gia_participants_count' => 0, 'gia_passed_count' => 0,
                'certificates_issued_count' => 0, 'certificates_with_honors_count' => 0,
                'staff_by_category' => ['qualification_category' => [], 'education_level' => []]],
        };

        return ['facts' => $facts, 'meta' => ['school_id' => self::SCHOOL,
            'period' => ['from' => in_array($form, ['daily_dashboard', 'academic_year'], true) ? self::DAY : '2026-09-01', 'to' => self::DAY],
            'form' => $form, 'source_version' => 'school.government_school_facts/1', 'as_of' => '2026-10-11T02:00:00.000+00:00',
            'computed_at' => '2026-10-12T09:00:00.000+00:00', 'completeness' => 'partial', 'revision' => 'sha256:'.str_repeat('a', 64),
            'generation' => $generation, 'suppression' => ['min_cell' => $form === 'daily_dashboard' ? 5 : null, 'cells' => []]]];
    }

    private function backfill(): SchoolFactsBackfill
    {
        $dir = __DIR__;
        while (! is_dir($dir.'/contracts/_shared')) {
            $parent = dirname($dir);
            if ($parent === $dir) {
                throw new LogicException('contracts/ not found');
            }
            $dir = $parent;
        }
        $catalog = new ContractCatalog($dir.'/contracts');
        $autoload = dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'government',
            sys_get_temp_dir().'/government-report-'.bin2hex(random_bytes(6)), $autoload))->start();

        return new SchoolFactsBackfill(new WireClient($catalog, $this->double->endpoint(), ['default' => 0.5]),
            app(SchoolFactInputs::class), app(TenantContext::class), $catalog);
    }
}
