<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Unit\Clients\Commerce;

use ContentStudio\Application\Ports\Commerce\CreditGateSubject;
use ContentStudio\Application\Ports\Commerce\CreditReservations;
use ContentStudio\Application\Ports\Commerce\GateDecision;
use ContentStudio\Infrastructure\Clients\Commerce\HttpCreditReservations;
use ContentStudio\Infrastructure\Unavailable\CommerceCreditReservations;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Consumer mapping only: mocked Commerce HTTP supplies no financial authority or U6 readiness. */
final class HttpCreditReservationsTest extends ServiceTestCase
{
    private const string SCHOOL = '01920000-0000-7000-8000-000000000001';

    private const string OTHER = '01920000-0000-7000-8000-000000000002';

    private const string RESERVATION = '01920000-0000-7000-8000-000000000003';

    private TenantContext $tenant;

    private MockHandler $http;

    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = app(TenantContext::class);
        $this->http = new MockHandler;
        DB::partialMock()->shouldReceive('transactionLevel')->andReturn(0)->byDefault();
    }

    public function test_exact_owner_command_preserves_context_and_replays_the_same_intent(): void
    {
        $context = $this->context();
        $client = $this->client($context, 120);
        foreach ([false, true] as $replay) {
            $this->reply(replayed: $replay);
            $decision = $this->reserve($client, '1.2501');
            self::assertTrue($decision->isReserved());
            self::assertNull($decision->accountId);
            self::assertSame(self::RESERVATION, $decision->reservationId);
            self::assertSame('2026-10-28T00:00:00Z', $decision->leaseExpiresAt);
        }
        self::assertCount(2, $this->history);
        $body = $this->body(0);
        self::assertSame($body, $this->body(1));
        self::assertSame($context->operationId, $body['operation_id']);
        self::assertSame($context->correlationId, $body['correlation_id']);
        self::assertSame($context->causationId, $body['causation_id']);
        self::assertSame($context->actorCredential, $body['actor_credential']);
        self::assertSame($context->reason, $body['reason']);
        self::assertSame($context->expectedRevision, $body['expected_revision']);
        self::assertSame(['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => 'reservations.reserve'], $body['scope']);
        self::assertSame(['account_ref' => 'school:'.self::SCHOOL, 'amount' => ['minor_units' => 12501, 'unit' => 'credit'],
            'purpose' => 'content_video_gen', 'lease_seconds' => 120], $body['payload']);
        foreach ($this->history as $call) {
            self::assertSame('POST', $call['request']->getMethod());
            self::assertSame('/internal/v1/reservations/reserve', $call['request']->getUri()->getPath());
            self::assertSame('Bearer '.str_repeat('x', 40), $call['request']->getHeaderLine('Authorization'));
            self::assertSame($context->correlationId, $call['request']->getHeaderLine('X-Correlation-Id'));
        }
    }

    public function test_minor_units_remain_exact_at_the_smallest_and_integer_limits(): void
    {
        $client = $this->client($this->context());
        foreach (['0.0001' => 1, '1' => 10000, '0001.20' => 12000,
            '900719925474.0993' => 9007199254740993, '922337203685477.5807' => PHP_INT_MAX] as $estimate => $minor) {
            $this->reply();
            self::assertTrue($this->reserve($client, (string) $estimate)->isReserved());
            self::assertSame($minor, $this->body(count($this->history) - 1)['payload']['amount']['minor_units']);
        }
    }

    public function test_invalid_amount_agent_and_lease_never_reach_commerce(): void
    {
        $client = $this->client($this->context());
        foreach (['0', '0.0000', '-1', '1e2', ' 1', '1 ', '1.00001', '0.00001', '1.', '.5', 'NaN',
            '922337203685477.5808', '999999999999999999999'] as $estimate) {
            $this->unavailable(fn () => $this->reserve($client, $estimate), 'wire:invalid:not_applied');
        }
        foreach (['', ' ', str_repeat('x', 256)] as $agent) {
            $this->unavailable(fn () => $this->reserve($client, agent: $agent), 'wire:invalid:not_applied');
        }
        $this->unavailable(fn () => $this->reserve($this->client($this->context(), -1)), 'wire:invalid:not_applied');
        self::assertSame([], $this->history);
    }

    public function test_only_explicit_not_applied_business_refusals_become_denials(): void
    {
        $client = $this->client($this->context());
        foreach ([['not_found', 404, 'commerce.account_not_found', 'no_account'],
            ['conflict', 409, 'commerce.insufficient_credits', 'insufficient_credits'],
            ['conflict', 409, 'commerce.overdue_invoice', 'overdue_invoice']] as [$code, $http, $reason, $expected]) {
            $this->error($code, $http, $reason);
            $decision = $this->reserve($client);
            self::assertTrue($decision->isDenied());
            self::assertSame($expected, $decision->reason);
            self::assertNull($decision->reservationId);
        }
    }

    public function test_errors_uncertainty_and_conflicts_never_become_business_denials(): void
    {
        $client = $this->client($this->context());
        foreach ([['forbidden', 403, 'commerce.insufficient_credits', 'not_applied', false],
            ['unauthenticated', 401, 'wire.bad_credentials', 'not_applied', false],
            ['idempotency_conflict', 409, 'commerce.operation_id_reused_with_different_body', 'not_applied', false],
            ['conflict', 409, 'commerce.account_ambiguous', 'not_applied', false],
            ['conflict', 409, 'commerce.insufficient_credits', 'unknown', false],
            ['conflict', 409, 'commerce.insufficient_credits', 'applied', false],
            ['conflict', 409, 'commerce.insufficient_credits', 'not_applied', true],
            ['unavailable', 503, 'commerce.unavailable', 'not_applied', true]] as [$code, $http, $reason, $outcome, $retryable]) {
            $before = count($this->history);
            $this->error($code, $http, $reason, $outcome, $retryable);
            $this->unavailable(fn () => $this->reserve($client), 'wire:'.$code.':'.$outcome);
            self::assertCount($before + 1, $this->history);
        }
    }

    public function test_timeout_is_unknown_without_release_or_retry_and_reconciliation_keeps_the_id(): void
    {
        $context = $this->context();
        $client = $this->client($context);
        $this->http->append(new RequestException('lost reply', new Request('POST', '/internal/v1/reservations/reserve')));
        $this->unavailable(fn () => $this->reserve($client), 'wire:timeout:unknown');
        self::assertCount(1, $this->history);
        $this->reply(replayed: true);
        self::assertTrue($this->reserve($client)->isReserved());
        self::assertCount(2, $this->history);
        self::assertSame($this->body(0), $this->body(1));
    }

    public function test_connect_failure_is_not_applied_and_malformed_or_pending_success_is_unknown(): void
    {
        $client = $this->client($this->context());
        $this->http->append(new ConnectException('connect failed', new Request('POST', '/internal/v1/reservations/reserve')));
        $this->unavailable(fn () => $this->reserve($client), 'wire:unavailable:not_applied');
        foreach ([['operation_id' => self::OTHER], ['status' => 'pending'], ['data' => []],
            ['data' => ['result' => ['reservation_id' => 'invalid', 'lease_expires_at' => 'invalid']]],
            ['data' => ['result' => ['reservation_id' => self::RESERVATION]]]] as $replace) {
            $this->reply($replace);
            $this->unavailable(fn () => $this->reserve($client), ($replace['status'] ?? null) === 'pending'
                ? 'wire:incomplete_reply:unknown' : 'wire:contract_violation:unknown');
        }
        $this->http->append(new Response(502, [], '<html>gateway</html>'));
        $this->unavailable(fn () => $this->reserve($client), 'wire:unavailable:unknown');
        self::assertCount(7, $this->history);
    }

    public function test_foreign_tenants_subjects_and_command_credentials_refuse_before_transport(): void
    {
        $client = $this->client($this->context());
        foreach ([TenantKey::platform(), new TenantKey('club', self::SCHOOL), new TenantKey('school', self::OTHER)] as $key) {
            $this->unavailable(fn () => $this->tenant->runFor($key,
                fn () => $client->reserve(new CreditGateSubject(schoolId: self::SCHOOL), 'content_video_gen', '1')), 'wire:forbidden:not_applied');
        }
        foreach ([new CreditGateSubject, new CreditGateSubject(userId: self::OTHER),
            new CreditGateSubject(schoolId: self::OTHER), new CreditGateSubject(schoolId: self::SCHOOL, userId: self::OTHER)] as $subject) {
            $this->unavailable(fn () => $this->tenant->runFor(new TenantKey('school', self::SCHOOL),
                fn () => $client->reserve($subject, 'content_video_gen', '1')), 'wire:forbidden:not_applied');
        }
        foreach ([['type' => 'platform', 'id' => null], ['id' => self::OTHER], ['owner' => 'ai'], ['purpose' => 'reservations.release']] as $scope) {
            $this->unavailable(fn () => $this->reserve($this->client($this->context($scope))), 'wire:forbidden:not_applied');
        }
        foreach ([null, '', ' '] as $credential) {
            $this->unavailable(fn () => $this->reserve($this->client($this->context(credential: $credential))), 'wire:forbidden:not_applied');
        }
        self::assertSame([], $this->history);
    }

    public function test_caller_transaction_refuses_before_transport(): void
    {
        DB::shouldReceive('transactionLevel')->andReturn(1);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Commerce reservation IO requires no caller transaction.');
        try {
            $this->reserve($this->client($this->context()));
        } finally {
            self::assertSame([], $this->history);
        }
    }

    public function test_prepared_reserve_declaration_does_not_enable_production_or_the_legacy_credit_probe(): void
    {
        $root = dirname(__DIR__, 7);
        $manifest = json_decode((string) file_get_contents($root.'/apps/content/service.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertContains('commerce.reservations.reserve', $manifest['consumes']['http']);
        self::assertNotContains('commerce.credit_reservations.reserve', $manifest['consumes']['http']);
        $names = ['CONTENT_COMMERCE_URL', 'CONTENT_COMMERCE_CREDENTIAL'];
        $saved = array_map('getenv', $names);
        try {
            putenv('CONTENT_COMMERCE_URL=https://commerce.invalid');
            putenv('CONTENT_COMMERCE_CREDENTIAL='.str_repeat('x', 40));
            foreach (['testing', 'production'] as $environment) {
                $this->app->instance('env', $environment);
                self::assertInstanceOf(CommerceCreditReservations::class, app(CreditReservations::class));
            }
            foreach (['content.application.content.pipeline.dispatchgenerationjobs.canAfford',
                'content.application.content.pipeline.firecontentmoduleedge.execute'] as $capability) {
                try {
                    ServiceCatalog::requireCapability($capability, 'content');
                    self::fail('U6 production admission must stay closed.');
                } catch (CapabilityUnavailable $error) {
                    self::assertSame($capability, $error->operation);
                }
            }
        } finally {
            foreach ($names as $i => $name) {
                putenv($saved[$i] === false ? $name : $name.'='.$saved[$i]);
            }
        }
    }

    private function client(CallContext $context, int $lease = 300): HttpCreditReservations
    {
        $stack = HandlerStack::create($this->http);
        $stack->push(Middleware::history($this->history));

        return new HttpCreditReservations(new WireClient(new ContractCatalog(dirname(__DIR__, 7).'/contracts'),
            new OwnerEndpoint('content', 'commerce', 'http://127.0.0.1:9', str_repeat('x', 40), true),
            http: new Client(['handler' => $stack])), $this->tenant, $context, $lease);
    }

    private function context(array $scope = [], ?string $credential = 'opaque-actor-credential'): CallContext
    {
        return new CallContext(CallContext::uuid(), CallContext::uuid(),
            array_replace(['type' => 'school', 'owner' => 'commerce', 'id' => self::SCHOOL, 'purpose' => 'reservations.reserve'], $scope),
            $credential, CallContext::uuid(), reason: 'content production');
    }

    private function reserve(HttpCreditReservations $client, string $estimate = '1', string $agent = 'content_video_gen'): GateDecision
    {
        return $this->tenant->runFor(new TenantKey('school', self::SCHOOL),
            fn () => $client->reserve(new CreditGateSubject(schoolId: self::SCHOOL), $agent, $estimate));
    }

    private function reply(array $replace = [], bool $replayed = false): void
    {
        $this->http->append(static function ($request) use ($replace, $replayed): Response {
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

            return new Response(200, ['Edufy-Idempotent-Replay' => $replayed ? 'true' : 'false'], json_encode(array_replace([
                'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null,
                'data' => ['result' => ['reservation_id' => self::RESERVATION, 'lease_expires_at' => '2026-10-28T00:00:00Z']],
            ], $replace), JSON_THROW_ON_ERROR));
        });
    }

    private function error(string $code, int $http, string $reason, string $outcome = 'not_applied', bool $retryable = false): void
    {
        $this->http->append(static function ($request) use ($code, $http, $reason, $outcome, $retryable): Response {
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

            return new Response($http, [], json_encode(['code' => $code, 'operation_id' => $body['operation_id'],
                'correlation_id' => $body['correlation_id'], 'retryable' => $retryable, 'outcome' => $outcome,
                'details' => [['reason' => $reason]]], JSON_THROW_ON_ERROR));
        });
    }

    private function body(int $index): array
    {
        return json_decode((string) $this->history[$index]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function unavailable(callable $attempt, string $reason): void
    {
        try {
            $attempt();
            self::fail('Uncertain or unauthorized reservation must fail closed.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('commerce.reservations.reserve', $error->operation);
            self::assertSame('commerce', $error->owner);
            self::assertSame($reason, $error->reason);
        }
    }
}
