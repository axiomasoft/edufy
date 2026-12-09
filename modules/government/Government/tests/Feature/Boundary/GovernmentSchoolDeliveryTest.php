<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Boundary;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Outbox\Relay;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Application\Reporting\SchoolFactsBackfill;
use Government\Application\SchoolFacts\SchoolFactInputs;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovSchoolFactBackfill;
use Government\Domain\Models\GovSchoolFactInput;
use Government\Domain\Models\Ministry;
use Government\Infrastructure\Messaging\SchoolFactsConsumer;
use Government\Infrastructure\SchoolFacts\DeliveredGovernmentSchoolFacts;
use Government\Infrastructure\SchoolFacts\LocalGovernmentSchoolFacts;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Real School and Government apps, SQL transport, runtime LOGINs, and the retained School HTTP boundary. */
final class GovernmentSchoolDeliveryTest extends ServiceTestCase
{
    private ?OwnerApplications $owners = null;

    private array $environment = [];

    protected function tearDown(): void
    {
        $this->owners?->stop();
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_real_school_and_government_deliver_dedupe_retry_and_preserve_incomplete_backfill(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        config(['queue.default' => 'database']);
        self::assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
        self::assertFalse(class_exists('Analytics\\Infrastructure\\Messaging\\SchoolFactsPublisher'));
        $this->owners = new OwnerApplications;
        $school = (string) Str::uuid7();
        $day = '2026-10-10';
        $publication = $this->school(['operation' => 'publish', 'school' => $school, 'day' => $day]);
        self::assertSame('school_runtime', $publication['login']);
        self::assertSame(1, $publication['published']);
        $eventId = $publication['event_id'];
        self::assertSame(['government.school_fact_inputs'], OwnerRuntimeFixture::catalogRecipients('analytics', SchoolFactsConsumer::NAME, 1));
        self::assertSame(1, app(Relay::class)->consumeLocal(SchoolFactsConsumer::CONSUMER_KEY));
        $this->tenant($school, function () use ($school, $day, $publication): void {
            $local = app(LocalGovernmentSchoolFacts::class)->dailyFacts($school, $day);
            self::assertEquals($publication['envelope']['facts'], array_diff_key($local, ['source_provenance' => true]));
            self::assertEquals($publication['envelope']['meta'], $local['source_provenance']);
            self::assertSame('partial', $local['source_provenance']['completeness']);
        });
        self::assertSame('completed', OwnerRuntimeFixture::deliveries($eventId)[0]->state);
        self::assertSame(1, OwnerRuntimeFixture::replayDeliveries($eventId, [SchoolFactsConsumer::CONSUMER_KEY]));
        self::assertSame(1, app(Relay::class)->consumeLocal(SchoolFactsConsumer::CONSUMER_KEY));
        self::assertSame(1, DB::table('carrier_inbox')->where('consumer_key', SchoolFactsConsumer::CONSUMER_KEY)->count());

        // SQL authentication is tied to session_user, never to a caller-supplied producer/consumer key.
        $this->denied(fn () => DB::select('SELECT integration.regconsumer(?)', ['school.jurisdiction_projection']));
        $this->denied(fn () => DB::select(Relay::APPEND_SQL, ['analytics', (string) Str::uuid7(), SchoolFactsConsumer::NAME, 1,
            '{}', json_encode($publication['envelope'], JSON_THROW_ON_ERROR), null, null, now()->toRfc3339String(), 'system', null, $school, false]));
        $this->denied(fn () => OwnerRuntimeFixture::foreignRead('school.org_schools'));
        try {
            $this->tenant((string) Str::uuid7(), fn () => app(LocalGovernmentSchoolFacts::class)->dailyFacts($school, $day));
            self::fail('A local read crossed the active school scope.');
        } catch (LogicException) {
        }

        $ministry = Ministry::factory()->federal()->create()->id;
        $actor = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->tenant($school, fn () => app(ChangeSchoolJurisdiction::class)->execute($school, $ministry, $actor, '2026-09-01'));
        $jurisdictionId = DB::table('carrier_outbox')->where('name', 'gov.school.jurisdiction_changed')->sole()->id;
        self::assertGreaterThanOrEqual(1, app(Relay::class)->publishPending());
        self::assertContains('school.jurisdiction_projection', OwnerRuntimeFixture::catalogRecipients('gov', 'gov.school.jurisdiction_changed', 1));
        $failed = $this->school(['operation' => 'consume', 'school' => $school, 'fail' => true]);
        self::assertSame(0, $failed['receipts']);
        self::assertSame(0, $failed['projection']['ministry_revision']);
        $delivery = $this->schoolDelivery($jurisdictionId);
        self::assertSame('pending', $delivery->state);
        self::assertSame(1, $delivery->attempts);
        OwnerRuntimeFixture::due($jurisdictionId);
        $applied = $this->school(['operation' => 'consume', 'school' => $school]);
        self::assertSame(['ministry_id' => $ministry, 'ministry_revision' => 1], $applied['projection']);
        self::assertSame(1, $applied['receipts']);
        self::assertSame('completed', $this->schoolDelivery($jurisdictionId)->state);
        self::assertSame(1, OwnerRuntimeFixture::replayDeliveries($jurisdictionId, ['school.jurisdiction_projection']));
        self::assertSame(1, $this->school(['operation' => 'consume', 'school' => $school])['receipts']);

        $secret = bin2hex(random_bytes(24));
        $url = $this->owners->serve('school', [['caller' => 'government', 'sha256' => hash('sha256', $secret), 'testing' => true,
            'operations' => ['school.facts.read']]]);
        foreach (['GOVERNMENT_SCHOOL_URL' => $url, 'GOVERNMENT_SCHOOL_CREDENTIAL' => $secret] as $key => $value) {
            $this->environment[$key] = getenv($key);
            putenv($key.'='.$value);
        }
        app(TenantContext::class)->runFor(TenantKey::platform(),
            fn () => app(PolicySnapshot::class)->remember('platform', null, 1, ['gov.aggregate_suppression_k' => 5], []));
        // The current owner feed explicitly lacks attested historical coverage: the local reader fails closed and backfill stays partial.
        $this->tenant($school, function () use ($school, $day): void {
            try {
                app(GovernmentSchoolFacts::class)->dailyFacts($school, $day);
                self::fail('Incomplete local facts were served.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('government.school.fact_inputs.daily_dashboard', $error->operation);
                self::assertSame('local_facts_incomplete', $error->reason);
            }
            $request = ['school_id' => $school, 'form' => 'daily_dashboard', 'day' => $day, 'min_cell' => 5];
            self::assertSame('partial', app(SchoolFactsBackfill::class)->run($request));
            $checkpoint = GovSchoolFactBackfill::query()->where('school_id', $school)->sole();
            self::assertNull($checkpoint->completed_at);
            self::assertSame('partial', app(SchoolFactsBackfill::class)->run($request));
            $pending = GovSchoolFactBackfill::query()->where('school_id', $school)->sole();
            self::assertSame($checkpoint->operation_id, $pending->operation_id);
            self::assertNull($pending->completed_at);
        });
        $client = new WireClient(app(ContractCatalog::class), new OwnerEndpoint('government', 'school', $url, $secret, true));
        $request = ['school_id' => $school, 'form' => 'daily_dashboard', 'day' => $day, 'min_cell' => 5];
        $wrongScope = new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'school', 'owner' => 'school', 'id' => (string) Str::uuid7(), 'purpose' => 'government.facts.backfill']);
        self::assertFalse($client->call('school.facts.read', $request, $wrongScope)->ok());
        $badClient = new WireClient(app(ContractCatalog::class), new OwnerEndpoint('government', 'school', $url, bin2hex(random_bytes(24)), true));
        self::assertFalse($badClient->call('school.facts.read', $request,
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => 'government.facts.backfill']))->ok());
        fwrite(STDOUT, 'Government/School transport '.json_encode(['school_login' => $publication['login'],
            'government_login' => 'government_runtime', 'facts_event' => $eventId, 'jurisdiction_event' => $jurisdictionId,
            'backfill' => 'partial', 'historical_coverage' => 'unattested'], JSON_THROW_ON_ERROR)."\n");
    }

    public function test_bounded_historical_backfill_resumes_real_owner_forms_and_refreshes_complete_years(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->owners = new OwnerApplications;
        $school = (string) Str::uuid7();
        $day = '2024-10-10';
        self::assertSame('school_runtime', $this->school(['operation' => 'create', 'school' => $school])['login']);
        $secret = bin2hex(random_bytes(24));
        $url = $this->owners->serve('school', [['caller' => 'government', 'sha256' => hash('sha256', $secret), 'testing' => true,
            'operations' => ['school.facts.read']]]);
        foreach (['GOVERNMENT_SCHOOL_URL' => $url, 'GOVERNMENT_SCHOOL_CREDENTIAL' => $secret] as $key => $value) {
            $this->environment[$key] = getenv($key);
            putenv($key.'='.$value);
        }
        app(TenantContext::class)->runFor(TenantKey::platform(),
            fn () => app(PolicySnapshot::class)->remember('platform', null, 1, ['gov.aggregate_suppression_k' => 5], []));

        $options = ['--school' => $school, '--form' => 'academic_year', '--from' => '2024-10-09', '--to' => '2024-10-11', '--limit' => 1];
        $this->artisan('government:facts:backfill', $options)->expectsOutput('2024-10-09 partial')
            ->expectsOutput('Next batch: --after=2024-10-09')->assertSuccessful();
        $intent = $this->tenant($school, fn () => GovSchoolFactBackfill::query()->sole());
        self::assertNull($intent->completed_at);
        $this->tenant($school, function () use ($school): void {
            $missing = app(SchoolFactInputs::class)->read($school, 'academic_year', '2024-10-09', '2024-10-09');
            self::assertNull($missing['facts']);
            self::assertSame('missing', $missing['meta']['completeness']);
        });

        // Populate actual owner tables after the missing attempt; no synthetic complete envelope is injected.
        $history = $this->school(['operation' => 'history', 'school' => $school]);
        self::assertSame('2024/2025', $history['forms']['academic_year']['facts']['name']);
        $this->artisan('government:facts:backfill', $options)->expectsOutput('2024-10-09 applied')->assertSuccessful();
        $this->tenant($school, function () use ($intent): void {
            $finished = GovSchoolFactBackfill::query()->sole();
            self::assertSame($intent->operation_id, $finished->operation_id);
            self::assertNotNull($finished->completed_at);
        });
        $this->artisan('government:facts:backfill', $options + ['--after' => '2024-10-09'])
            ->expectsOutput('2024-10-10 applied')->expectsOutput('Next batch: --after=2024-10-10')->assertSuccessful();
        $this->tenant($school, function (): void {
            self::assertSame(2, GovSchoolFactBackfill::query()->count());
            self::assertSame(['2024-10-09', '2024-10-10'], GovSchoolFactInput::query()->orderBy('period_to')->pluck('period_to')->all());
        });

        $requests = [
            'daily_dashboard' => ['day' => $day, 'min_cell' => 5],
            'academic_year' => ['date' => $day],
            'contingent_counts' => ['snapshot_date' => $day, 'year_start' => '2024-09-01'],
            'report_counts' => ['snapshot_date' => $day, 'year_start' => '2024-09-01', 'academic_year_id' => $history['year']],
        ];
        $this->tenant($school, function () use ($school, $day, $history, $requests): void {
            $backfill = app(SchoolFactsBackfill::class);
            foreach ($requests as $form => $parameters) {
                $request = ['school_id' => $school, 'form' => $form] + $parameters;
                self::assertSame($form === 'academic_year' ? 'complete' : 'partial', $backfill->run($request));
                $stored = app(SchoolFactInputs::class)->read($school, $form, $parameters['year_start'] ?? $day, $day);
                self::assertEquals($history['forms'][$form]['facts'], $stored['facts']);
                self::assertSame($history['forms'][$form]['meta']['revision'], $stored['meta']['revision']);
                self::assertSame('school.government_school_facts/1', $stored['meta']['source_version']);
                self::assertSame($school, $stored['meta']['school_id']);
                self::assertSame($form === 'academic_year' ? 'complete' : 'partial', $stored['meta']['completeness']);
            }
            $daily = app(LocalGovernmentSchoolFacts::class)->dailyFacts($school, $day);
            self::assertNull($daily['attendance_rate']);
            self::assertNull($daily['avg_mark']);
            self::assertNull($daily['students_active_count']);
            self::assertSame([$history['class'] => null], $daily['students_active_by_class']);
            self::assertSame(1, $daily['classes_count']);
            self::assertSame(1, $daily['staff_active_count']);
            $contingent = app(LocalGovernmentSchoolFacts::class)->contingentCounts($school, $day, '2024-09-01');
            self::assertSame(1, $contingent['students_total']);
            self::assertSame([5 => 1], $contingent['students_by_grade']);
            self::assertSame(1, $contingent['admissions_count']);
            self::assertSame(1, $contingent['staff_total']);
            $report = app(LocalGovernmentSchoolFacts::class)->reportCounts($school, $history['year'], $day, '2024-09-01');
            self::assertSame(1, $report['certificates_issued_count']);
            self::assertSame(1, $report['certificates_with_honors_count']);
            self::assertSame(['unknown' => 1], $report['staff_by_category']['qualification_category']);

            // Before the known history there is no projection or employment evidence, not a complete empty export.
            self::assertSame('partial', $backfill->run(['school_id' => $school, 'form' => 'daily_dashboard', 'day' => '2023-10-10', 'min_cell' => 5]));
            $empty = app(LocalGovernmentSchoolFacts::class)->dailyFacts($school, '2023-10-10');
            self::assertSame([], $empty['students_active_by_class']);
            self::assertSame(0, $empty['students_active_count']);
            self::assertNull($empty['source_provenance']['as_of']);
            self::assertSame(0, $empty['source_provenance']['generation']);
            self::assertSame('missing', $empty['source_provenance']['completeness']);
            self::assertSame('partial', $backfill->run(['school_id' => $school, 'form' => 'contingent_counts',
                'snapshot_date' => '2023-10-10', 'year_start' => '2023-09-01']));
            $emptyCounts = app(LocalGovernmentSchoolFacts::class)->contingentCounts($school, '2023-10-10', '2023-09-01');
            self::assertSame(0, $emptyCounts['students_total']);
            self::assertSame([], $emptyCounts['students_by_grade']);
            self::assertSame(0, $emptyCounts['staff_total']);

            // Incomplete delivered forms fail closed. There is no School HTTP read fallback.
            $reader = app(GovernmentSchoolFacts::class);
            self::assertInstanceOf(DeliveredGovernmentSchoolFacts::class, $reader);
            foreach ([
                fn () => $reader->dailyFacts($school, $day),
                fn () => $reader->contingentCountsWithMeta($school, $day, '2024-09-01'),
                fn () => $reader->reportCountsWithMeta($school, $history['year'], $day, '2024-09-01'),
            ] as $read) {
                try {
                    $read();
                    self::fail('Incomplete local facts were served.');
                } catch (CapabilityUnavailable $error) {
                    self::assertSame('local_facts_incomplete', $error->reason);
                }
            }
            $this->assertSame(5, GovSchoolFactBackfill::query()->whereNull('completed_at')->count());
        });

        $before = $this->tenant($school, fn () => app(SchoolFactInputs::class)->read($school, 'academic_year', '2024-10-09', '2024-10-09'));
        $this->school(['operation' => 'correct-year', 'school' => $school, 'year' => $history['year']]);
        $this->artisan('government:facts:backfill', $options + ['--refresh' => true])->assertSuccessful();
        $this->tenant($school, function () use ($school, $before): void {
            $current = app(SchoolFactInputs::class)->read($school, 'academic_year', '2024-10-09', '2024-10-09');
            self::assertSame('2024/2025 corrected', $current['facts']['name']);
            self::assertNotSame($before['meta']['revision'], $current['meta']['revision']);
            self::assertGreaterThanOrEqual($before['meta']['generation'], $current['meta']['generation']);
        });
        $this->owners->stop();
        $this->artisan('government:facts:backfill', $options)->expectsOutput('2024-10-09 complete')->assertSuccessful();
        $this->tenant($school, function () use ($school): void {
            self::assertSame('2024/2025 corrected', app(GovernmentSchoolFacts::class)->academicYearOn($school, '2024-10-09')['name']);
            $reader = new DeliveredGovernmentSchoolFacts(app(SchoolFactInputs::class), app(LocalGovernmentSchoolFacts::class), static fn (): int => 5);
            try {
                $reader->dailyFacts($school, '2024-10-10');
                self::fail('Partial history was authorized as locally complete.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('government.school.fact_inputs.daily_dashboard', $error->operation);
                self::assertSame('local_facts_incomplete', $error->reason);
            }
        });
        try {
            $this->tenant((string) Str::uuid7(), fn () => app(SchoolFactsBackfill::class)->run(['school_id' => $school,
                'form' => 'academic_year', 'date' => $day]));
            self::fail('Historical backfill crossed the active school scope.');
        } catch (LogicException) {
        }
    }

    private function tenant(string $school, callable $callback): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school), $callback);
    }

    private function school(array $input): array
    {
        return $this->owners->run('school', 'modules/school/Analytics/tests/Fixtures/government-delivery.php', $input);
    }

    private function schoolDelivery(string $eventId): object
    {
        return array_values(array_filter(OwnerRuntimeFixture::deliveries($eventId),
            static fn (object $row): bool => $row->consumer_key === 'school.jurisdiction_projection'))[0];
    }

    private function denied(callable $operation): void
    {
        try {
            $operation();
            self::fail('A foreign runtime operation was authorized.');
        } catch (QueryException $error) {
            self::assertSame('42501', $error->errorInfo[0]);
        }
    }
}
