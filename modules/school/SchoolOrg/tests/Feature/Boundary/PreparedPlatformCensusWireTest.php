<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Boundary;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\SchoolCensusConsumerFixture;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use SchoolOrg\Domain\Models\School;

require_once dirname(__DIR__, 6).'/tools/testing/SchoolCensusConsumerFixture.php';

/** Actual prepared Platform consumer and SchoolOrg handler; all owner replies come from its HTTP kernel. */
final class PreparedPlatformCensusWireTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const BEARER = 'prepared-platform-census-test-only-0001';

    private const CENSUS = '01920000-0000-7000-8000-0000000000c1';

    private const ROWS = [
        ['id' => '01920000-0000-7000-8000-000000000002', 'is_active' => true],
        ['id' => '01920000-0000-7000-8000-000000000004', 'is_active' => false],
        ['id' => '01920000-0000-7000-8000-000000000006', 'is_active' => true],
        ['id' => '01920000-0000-7000-8000-000000000008', 'is_active' => false],
        ['id' => '01920000-0000-7000-8000-00000000000a', 'is_active' => true],
    ];

    private array $requests = [];

    private array $responses = [];

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        self::assertSame('school_runtime', DB::selectOne('SELECT session_user AS login')->login);
        self::assertSame([], config('school.wire.tenant_census_machine_grants'));
        config(['school.wire.credentials' => [[
            'caller' => 'platform', 'sha256' => hash('sha256', self::BEARER), 'testing' => true,
            'operations' => ['school.tenants.census', 'school.tenants.read'],
        ]]]);
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_real_owner_pages_are_traversed_completely_and_terminal_proof_is_revalidated(): void
    {
        $this->seedSchools();
        $this->grant();
        $census = $this->consumer()->collect(self::CENSUS, 2);

        self::assertSame(self::ROWS, $census['tenants']);
        self::assertSame(5, $census['count']);
        self::assertTrue($census['complete']);
        self::assertNull($census['next_cursor']);
        self::assertSame(2, $census['limit']);
        self::assertCount(4, $this->requests);
        $digest = hash('sha256', 'school.tenants.census:v1');
        foreach (self::ROWS as $row) {
            $digest = hash('sha256', $digest.':'.$row['id'].':'.($row['is_active'] ? '1' : '0'));
        }
        self::assertSame($digest, $census['digest']);
        self::assertSame([2, 4, 5, 5], array_column(array_column($this->responses, 'page'), 'count'));
        self::assertSame([false, false, true, true], array_column(array_column($this->responses, 'page'), 'complete'));
        foreach ($this->requests as $i => $request) {
            self::assertSame(['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'tenants.census'], $request['scope']);
            self::assertSame(self::CENSUS, $request['correlation_id']);
            self::assertSame($i === 0 ? null : self::CENSUS, $request['causation_id']);
            self::assertNull($request['actor_credential']);
            self::assertSame(2, $request['payload']['limit']);
            self::assertSame($i === 0 ? null : $this->responses[$i - 1]['page']['proof'], $request['payload']['cursor']);
            self::assertSame(self::CENSUS, $this->responses[$i]['page']['census_id']);
            self::assertSame($census['generation'], $this->responses[$i]['page']['generation']);
        }
        self::assertSame(self::CENSUS, $this->requests[0]['operation_id']);
        self::assertCount(4, array_unique(array_column($this->requests, 'operation_id')));
        self::assertSame([], $this->responses[3]['page']['tenants']);
        self::assertSame(array_replace($this->responses[2]['page'], ['tenants' => []]), $this->responses[3]['page']);
        self::assertSame($census['proof'], $this->requests[3]['payload']['cursor']);
    }

    public function test_empty_owner_is_complete_but_missing_owner_source_cannot_collect_or_revalidate_empty(): void
    {
        $this->grant();
        $consumer = $this->consumer();
        $empty = $consumer->collect(self::CENSUS, 2);
        self::assertSame([], $empty['tenants']);
        self::assertSame(0, $empty['count']);
        self::assertSame(hash('sha256', 'school.tenants.census:v1'), $empty['digest']);
        self::assertTrue($empty['complete']);
        self::assertNull($empty['next_cursor']);
        self::assertCount(2, $this->requests);
        DB::connection('fixture_admin')->statement('ALTER TABLE org_schools RENAME TO census_unavailable');
        try {
            $this->unavailable(fn () => $consumer->collect(self::CENSUS, 2), 'wire:unavailable:not_applied');
            $this->unavailable(fn () => $consumer->revalidate($empty), 'wire:unavailable:not_applied');
            self::assertSame([200, 200, 503, 503], array_column($this->responses, 'status'));
        } finally {
            DB::connection('fixture_admin')->statement('ALTER TABLE census_unavailable RENAME TO org_schools');
        }
    }

    public function test_committed_mutation_after_a_partial_page_prevents_returning_a_prefix(): void
    {
        $this->seedSchools();
        $this->grant();
        $consumer = $this->consumer(function (int $index): void {
            if ($index === 0) {
                DB::connection('fixture_admin')->transaction(fn () => DB::connection('fixture_admin')->table('org_schools')
                    ->where('id', self::ROWS[0]['id'])->update(['is_active' => false]));
            }
        });
        $this->unavailable(fn () => $consumer->collect(self::CENSUS, 2), 'wire:conflict:not_applied');
        self::assertCount(2, $this->requests);
        self::assertFalse($this->responses[0]['page']['complete']);
        self::assertSame('school.census_stale_restart', $this->responses[1]['body']['details'][0]['reason']);
    }

    public function test_committed_mutation_between_terminal_page_and_final_validation_prevents_completion(): void
    {
        $this->seedSchools();
        $this->grant();
        $consumer = $this->consumer(function (int $index): void {
            if ($index === 2) {
                DB::connection('fixture_admin')->transaction(fn () => DB::connection('fixture_admin')->table('org_schools')
                    ->where('id', self::ROWS[0]['id'])->delete());
            }
        });
        $this->unavailable(fn () => $consumer->collect(self::CENSUS, 2), 'wire:conflict:not_applied');
        self::assertCount(4, $this->requests);
        self::assertTrue($this->responses[2]['page']['complete']);
        self::assertSame($this->responses[2]['page']['proof'], $this->requests[3]['payload']['cursor']);
        self::assertSame('school.census_stale_restart', $this->responses[3]['body']['details'][0]['reason']);
    }

    public function test_previously_collected_proof_becomes_stale_after_a_real_school_commit(): void
    {
        $this->seedSchools();
        $this->grant();
        $consumer = $this->consumer();
        $census = $consumer->collect(self::CENSUS, 2);
        DB::connection('fixture_admin')->transaction(fn () => DB::connection('fixture_admin')->table('org_schools')
            ->where('id', self::ROWS[1]['id'])->update(['is_active' => true]));
        $this->unavailable(fn () => $consumer->revalidate($census), 'wire:conflict:not_applied');
        self::assertSame('school.census_stale_restart', $this->responses[4]['body']['details'][0]['reason']);
        $fresh = $consumer->collect((string) Str::uuid7(), 2);
        self::assertNotSame($census['generation'], $fresh['generation']);
        self::assertNotSame($census['digest'], $fresh['digest']);
        self::assertTrue($fresh['tenants'][1]['is_active']);
    }

    public function test_census_and_legacy_machine_grants_are_separate_and_default_deny(): void
    {
        config(['school.wire.tenant_directory_machine_grants' => ['platform' => ['school']]]);
        $consumer = $this->consumer();
        $this->unavailable(fn () => $consumer->collect(self::CENSUS, 2), 'wire:forbidden:not_applied');
        $this->grant();
        config(['school.wire.tenant_directory_machine_grants' => []]);
        self::assertSame([], $consumer->collect(self::CENSUS, 2)['tenants']);
        $this->postJson('/internal/v1/tenants/read', [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => self::CENSUS, 'causation_id' => null,
            'actor_credential' => null, 'reason' => null,
            'scope' => ['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'tenants.read'],
            'payload' => ['after_id' => null, 'limit' => 2],
        ], ['Authorization' => 'Bearer '.self::BEARER])->assertForbidden();
        config(['school.wire.credentials.0.operations' => ['school.tenants.read']]);
        $this->unavailable(fn () => $consumer->collect(self::CENSUS, 2), 'wire:forbidden:not_applied');
        $this->unavailable(fn () => $this->consumer(bearer: 'unknown-census-bearer-00000000000001')->collect(self::CENSUS, 2), 'wire:unauthenticated:not_applied');
    }

    #[DataProvider('lostReplies')]
    public function test_lost_real_owner_reply_fails_closed_and_explicit_retry_repeats_identical_pages(int $lostIndex): void
    {
        $this->seedSchools(3);
        $this->grant();
        $consumer = $this->consumer(function (int $index, RequestInterface $request) use ($lostIndex): void {
            if ($index === $lostIndex) {
                self::assertSame(200, $this->responses[$index]['status']);
                throw new RequestException('Test-only reply loss after actual owner response.', $request);
            }
        });
        $this->unavailable(fn () => $consumer->collect(self::CENSUS, 2), 'wire:timeout:unknown');
        self::assertCount($lostIndex + 1, $this->requests, 'No automatic retry or prefix may escape after reply loss.');
        $retryStart = count($this->requests);
        $census = $consumer->collect(self::CENSUS, 2);
        self::assertSame(array_slice(self::ROWS, 0, 3), $census['tenants']);
        self::assertCount($retryStart + 3, $this->requests);
        for ($index = 0; $index <= $lostIndex; $index++) {
            self::assertSame($this->requests[$index]['payload'], $this->requests[$retryStart + $index]['payload']);
            self::assertSame($this->responses[$index]['page'], $this->responses[$retryStart + $index]['page']);
        }
        self::assertSame(self::CENSUS, $this->requests[$retryStart]['operation_id']);
        self::assertSame([], $this->responses[$retryStart + 2]['page']['tenants']);
        self::assertSame($census['proof'], $this->requests[$retryStart + 2]['payload']['cursor']);
    }

    public static function lostReplies(): iterable
    {
        yield 'initial page' => [0];
        yield 'continuation page' => [1];
        yield 'final proof revalidation' => [2];
    }

    private function seedSchools(int $count = 5): void
    {
        foreach (array_reverse(array_slice(self::ROWS, 0, $count)) as $row) {
            School::factory()->create($row);
        }
    }

    private function grant(): void
    {
        config(['school.wire.tenant_census_machine_grants' => ['platform' => ['school']]]);
    }

    private function consumer(?Closure $afterReply = null, string $bearer = self::BEARER): object
    {
        return SchoolCensusConsumerFixture::consumer(function (RequestInterface $request) use ($afterReply): PromiseInterface {
            self::assertSame(0, DB::transactionLevel());
            self::assertSame('/internal/v1/tenants/census', $request->getUri()->getPath());
            $this->app->forgetInstance(WireKernel::class);
            $this->app->forgetInstance(CredentialStore::class);
            foreach (app('router')->getRoutes() as $route) {
                $route->flushController();
            }
            $index = count($this->requests);
            $this->requests[] = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $response = $this->call($request->getMethod(), $request->getUri()->getPath(), server: [
                'HTTP_AUTHORIZATION' => $request->getHeaderLine('Authorization'),
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            ], content: (string) $request->getBody());
            $body = $response->json();
            $this->responses[] = ['status' => $response->getStatusCode(), 'body' => $body, 'page' => $body['data']['result'] ?? null];
            self::assertSame(0, DB::transactionLevel());
            if ($afterReply !== null) {
                $afterReply($index, $request);
            }

            return Create::promiseFor(new Response($response->getStatusCode(), ['Content-Type' => 'application/json'], $response->getContent()));
        }, $bearer);
    }

    private function unavailable(Closure $operation, string $reason): void
    {
        try {
            $operation();
            self::fail('An incomplete, stale or unauthorized census escaped to Platform.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('school.tenants.census', $error->operation);
            self::assertSame('school', $error->owner);
            self::assertSame($reason, $error->reason);
        }
    }
}
