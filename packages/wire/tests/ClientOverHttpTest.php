<?php

declare(strict_types=1);

namespace Edufy\Wire\Tests;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use Edufy\Wire\Testing\DoubleServer;
use Edufy\Wire\WireConfigurationError;

/** The real Guzzle client against a ContractDouble served by php -S: six scenarios + transport failures. */
final class ClientOverHttpTest extends WireTestCase
{
    private ?DoubleServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    private function server(string $owner, string $caller): DoubleServer
    {
        return $this->server = (new DoubleServer(self::contractsDir(), $owner, $caller, $this->runDir("double-{$owner}"), dirname(__DIR__).'/vendor/autoload.php'))->start();
    }

    private function ctx(int $n, ?string $actor = 'opaque-actor'): CallContext
    {
        return new CallContext(self::uuid($n), self::uuid(500 + $n), ['type' => 'school', 'owner' => 'commerce', 'id' => self::uuid(9), 'purpose' => 'ai.run'], $actor);
    }

    public function test_six_scenarios_for_a_command(): void
    {
        $s = $this->server('commerce', 'ai');
        $client = new WireClient(self::catalog(), $s->endpoint(), ['default' => 0.5, 'sensitive' => 0.5]);
        $payload = ['account_ref' => 'acct-1', 'amount' => ['minor_units' => 1000, 'unit' => 'XCR'], 'purpose' => 'ai.run', 'lease_seconds' => 600];
        $op = 'commerce.reservations.reserve';

        $s->plan([$op => ['scenario' => 'success']]);
        $r = $client->call($op, $payload, $this->ctx(1));
        self::assertTrue($r->ok());
        self::assertSame([200, Outcome::Applied, false], [$r->httpStatus, $r->outcome, $r->replayed]);

        $s->plan([$op => ['scenario' => 'duplicate']]);
        $first = $client->call($op, $payload, $this->ctx(2));
        $again = $client->call($op, $payload, $this->ctx(2));
        self::assertTrue($again->ok() && $again->replayed);
        self::assertSame($first->data, $again->data);
        $changed = $client->call($op, ['lease_seconds' => 60] + $payload, $this->ctx(2));
        self::assertSame([ErrorCode::IdempotencyConflict, Outcome::NotApplied], [$changed->error, $changed->outcome]);

        $s->plan([$op => ['scenario' => 'reject']]);
        $r = $client->call($op, $payload, $this->ctx(3));
        self::assertSame([ErrorCode::Invalid, Outcome::NotApplied, false], [$r->error, $r->outcome, $r->retryable]);

        $s->plan([$op => ['scenario' => 'unavailable']]);
        $r = $client->call($op, $payload, $this->ctx(4));
        self::assertSame([ErrorCode::Unavailable, Outcome::NotApplied, true], [$r->error, $r->outcome, $r->retryable]);

        $s->plan([$op => ['scenario' => 'stale']]);
        $r = $client->call($op, $payload, $this->ctx(5));
        self::assertSame([ErrorCode::StaleRevision, 409], [$r->error, $r->httpStatus]);

        $s->plan([$op => ['scenario' => 'timeout', 'delay_ms' => 1500]]);
        $r = $client->call($op, $payload, $this->ctx(6));
        self::assertSame([ErrorCode::Timeout, Outcome::Unknown, true], [$r->error, $r->outcome, $r->retryable]);
        self::assertTrue($r->mustReconcile());
    }

    public function test_consumer_drift_is_caught_before_sending_and_by_the_double(): void
    {
        $s = $this->server('commerce', 'ai');
        $client = new WireClient(self::catalog(), $s->endpoint());
        $r = $client->call('commerce.reservations.reserve', ['account_ref' => 'acct-1', 'amount' => 10.5], $this->ctx(7));
        self::assertSame([ErrorCode::Invalid, null], [$r->error, $r->httpStatus], 'rejected locally, nothing sent');

        $s->plan(['commerce.reservations.status' => ['scenario' => 'success', 'data' => ['result' => ['reservation_id' => 'bogus']]]]);
        $r = $client->call('commerce.reservations.status', ['reservation_id' => self::uuid(8)], $this->ctx(8));
        self::assertSame([ErrorCode::Unavailable, 503], [$r->error, $r->httpStatus], 'a double answer outside the owner schema is not a success');
    }

    public function test_connection_refused_is_not_applied_and_production_endpoint_guards(): void
    {
        $client = new WireClient(self::catalog(), new OwnerEndpoint('ai', 'commerce', 'http://127.0.0.1:9', str_repeat('x', 40), testing: true));
        $r = $client->call('commerce.reservations.status', ['reservation_id' => self::uuid(10)], $this->ctx(10));
        self::assertSame([ErrorCode::Unavailable, Outcome::NotApplied], [$r->error, $r->outcome]);

        foreach ([['http://commerce.internal', str_repeat('a', 40)], ['https://commerce.internal', 'qqqq'], ['https://commerce.internal', 'test-'.str_repeat('a', 40)]] as [$url, $cred]) {
            try {
                new OwnerEndpoint('ai', 'commerce', $url, $cred);
                self::fail('production endpoint accepted '.$url);
            } catch (WireConfigurationError $e) {
                self::assertStringNotContainsString($cred, $e->getMessage());
            }
        }
        self::assertStringNotContainsString('opaque-actor', print_r($this->ctx(11), true));
        self::assertStringNotContainsString(str_repeat('x', 40), print_r(new OwnerEndpoint('ai', 'commerce', 'http://x', str_repeat('x', 40), true), true));
    }
}
