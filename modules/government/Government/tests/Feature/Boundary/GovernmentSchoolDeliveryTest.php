<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Boundary;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Outbox\Relay;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Government\Application\Ports\School\GovernmentSchoolFacts;
use Government\Application\Reporting\SchoolFactsBackfill;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Models\GovSchoolFactBackfill;
use Government\Domain\Models\Ministry;
use Government\Infrastructure\Messaging\SchoolFactsConsumer;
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
        $this->denied(fn () => DB::select('SELECT id FROM school.org_schools LIMIT 1'));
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
            'operations' => ['school.facts.read', 'school.government_school_facts.daily_facts']]]);
        foreach (['GOVERNMENT_SCHOOL_URL' => $url, 'GOVERNMENT_SCHOOL_CREDENTIAL' => $secret] as $key => $value) {
            $this->environment[$key] = getenv($key);
            putenv($key.'='.$value);
        }
        app(TenantContext::class)->runFor(TenantKey::platform(),
            fn () => app(PolicySnapshot::class)->remember('platform', null, 1, ['gov.aggregate_suppression_k' => 5], []));
        // The current owner feed explicitly lacks attested historical coverage: fallback and backfill retain partial.
        $this->tenant($school, function () use ($school, $day): void {
            $facts = app(GovernmentSchoolFacts::class)->dailyFacts($school, $day);
            self::assertSame('partial', $facts['source_provenance']['completeness']);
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
