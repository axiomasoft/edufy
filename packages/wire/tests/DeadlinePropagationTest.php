<?php

declare(strict_types=1);

namespace Edufy\Wire\Tests;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PersistentCurlTransport;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Deadline;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;

final class DeadlinePropagationTest extends WireTestCase
{
    public function test_incoming_budget_is_strictly_parsed_and_locally_capped(): void
    {
        foreach ([2000, 8000] as $cap) {
            foreach ([null, '', 'abc', '-5', ' 5', "5\n", '1234567890', '999999', '0120', '0'] as $header) {
                $start = hrtime(true);
                $remaining = Deadline::fromIncomingHeader($header, $cap)->remainingMs();
                $expected = match ($header) {
                    '0' => 0,
                    '0120' => 120,
                    default => $cap,
                };
                self::assertLessThanOrEqual($expected, $remaining);
                self::assertGreaterThanOrEqual($expected - (int) ceil((hrtime(true) - $start) / 1_000_000), $remaining);
            }
        }
    }

    public function test_outbound_and_sql_budgets_leave_time_to_return(): void
    {
        $large = Deadline::fromRemainingMs(10000);
        self::assertSame(2000, $large->outboundBudgetMs(2000));
        self::assertSame(1500, $large->sqlStatementTimeoutMs());
        self::assertSame(5000, $large->sqlStatementTimeoutMs('sensitive'));

        $small = Deadline::fromRemainingMs(400);
        $before = $small->remainingMs();
        $budget = $small->outboundBudgetMs(2000);
        self::assertNotNull($budget);
        self::assertGreaterThanOrEqual($small->remainingMs() - 50, $budget);
        self::assertLessThanOrEqual($before - 50, $budget);
        self::assertNull(Deadline::fromRemainingMs(149)->outboundBudgetMs(2000));
        $expired = Deadline::fromRemainingMs(-10);
        self::assertTrue($expired->isExhausted());
        self::assertSame(100, $expired->sqlStatementTimeoutMs());
    }

    public function test_preflight_refusal_leaves_the_transport_untouched(): void
    {
        $mock = new MockHandler([new Response(503)]);
        $result = $this->client($mock)->call('commerce.reservations.status', ['reservation_id' => self::uuid(3)], $this->context(Deadline::fromRemainingMs(80)));
        self::assertSame([ErrorCode::Timeout, Outcome::NotApplied, true, null], [$result->error, $result->outcome, $result->retryable, $result->httpStatus]);
        self::assertSame([['reason' => 'wire.deadline_exceeded']], $result->details);
        self::assertCount(1, $mock);
        self::assertNull($mock->getLastRequest());
    }

    public function test_deadline_and_child_trace_travel_only_in_headers(): void
    {
        $mock = new MockHandler([new Response(503), new Response(503)]);
        $client = $this->client($mock);
        $trace = str_repeat('ab', 16);
        $parentSpan = str_repeat('11', 8);
        $payload = ['reservation_id' => self::uuid(3)];
        $deadline = Deadline::fromRemainingMs(450);
        $context = $this->context($deadline, "00-{$trace}-{$parentSpan}-00");
        $envelope = json_encode($this->context()->envelope($payload, false), JSON_THROW_ON_ERROR);
        $before = $deadline->remainingMs();
        $previousSpan = null;
        for ($i = 0; $i < 2; $i++) {
            self::assertSame(503, $client->call('commerce.reservations.status', $payload, $context)->httpStatus);
            $request = $mock->getLastRequest();
            self::assertSame($envelope, (string) $request->getBody());
            self::assertSame($context->correlationId, $request->getHeaderLine('X-Correlation-Id'));
            $ms = (int) $request->getHeaderLine(Deadline::HEADER);
            self::assertLessThanOrEqual($before - 50, $ms);
            self::assertGreaterThanOrEqual($deadline->remainingMs() - 50, $ms);
            self::assertGreaterThanOrEqual(100, $ms);
            $options = $mock->getLastOptions();
            self::assertSame($ms / 1000.0, $options['timeout']);
            self::assertSame(min(0.5, $options['timeout']), $options['connect_timeout']);
            $child = $request->getHeaderLine('traceparent');
            self::assertMatchesRegularExpression("/^00-{$trace}-(?!0{16})[a-f0-9]{16}-00$/D", $child);
            $span = explode('-', $child)[2];
            self::assertNotSame($parentSpan, $span);
            self::assertNotSame($previousSpan, $span);
            $previousSpan = $span;
        }
    }

    public function test_invalid_parents_are_replaced_and_missing_deadline_uses_local_budget(): void
    {
        foreach ([null, 'not-a-trace', '00-'.str_repeat('0', 32).'-1111111111111111-00', '00-'.str_repeat('a', 32).'-0000000000000000-00'] as $parent) {
            $mock = new MockHandler([new Response(503)]);
            $context = $this->context(traceparent: $parent);
            self::assertSame(503, $this->client($mock)->call('commerce.reservations.status', ['reservation_id' => self::uuid(3)], $context)->httpStatus);
            $request = $mock->getLastRequest();
            self::assertSame('2000', $request->getHeaderLine(Deadline::HEADER));
            self::assertSame(2.0, $mock->getLastOptions()['timeout']);
            self::assertSame(0.5, $mock->getLastOptions()['connect_timeout']);
            $trace = str_replace('-', '', $context->correlationId);
            self::assertMatchesRegularExpression("/^00-{$trace}-(?!0{16})[a-f0-9]{16}-01$/D", $request->getHeaderLine('traceparent'));
        }
    }

    public function test_transport_shares_only_dns_and_connections_and_call_requires_inspection(): void
    {
        self::assertSame([\CURL_LOCK_DATA_DNS, \CURL_LOCK_DATA_CONNECT], PersistentCurlTransport::SHARED_LOCK_DATA);
        $client = PersistentCurlTransport::createClient(['handler' => new MockHandler(), 'curl' => [\CURLOPT_TCP_NODELAY => true]]);
        self::assertInstanceOf(ClientInterface::class, $client);
        self::assertTrue($client->getConfig('curl')[\CURLOPT_TCP_NODELAY]);
        self::assertInstanceOf(\CurlSharePersistentHandle::class, $client->getConfig('curl')[\CURLOPT_SHARE]);
        $attributes = (new \ReflectionMethod(WireClient::class, 'call'))->getAttributes(\NoDiscard::class);
        self::assertCount(1, $attributes);
        self::assertInstanceOf(\NoDiscard::class, $attributes[0]->newInstance());
    }

    private function client(MockHandler $mock): WireClient
    {
        $endpoint = new OwnerEndpoint('ai', 'commerce', 'http://commerce.test', str_repeat('x', 40), testing: true);

        return new WireClient(self::catalog(), $endpoint, http: new Client(['handler' => $mock]));
    }

    private function context(?Deadline $deadline = null, ?string $traceparent = null): CallContext
    {
        return new CallContext(self::uuid(1), self::uuid(2), ['type' => 'school', 'owner' => 'commerce', 'id' => self::uuid(9), 'purpose' => 'ai.run'],
            deadline: $deadline, traceparent: $traceparent);
    }
}
