<?php

declare(strict_types=1);

namespace Edufy\Wire\Tests;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Deadline;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/** P-3: the chassis probe stops every request while a local SQL transaction is open; nothing reaches the network. */
final class TransactionGuardTest extends WireTestCase
{
    protected function tearDown(): void
    {
        WireClient::refuseInsideTransaction(null);
    }

    public function test_an_open_transaction_refuses_calls_and_bytes_without_sending(): void
    {
        $mock = new MockHandler([new Response(204)]);
        $client = new WireClient(self::catalog(), new OwnerEndpoint('ai', 'commerce', 'http://commerce.test', str_repeat('x', 40), testing: true), WireClient::BUDGETS, new Client(['handler' => HandlerStack::create($mock)]));
        $open = true;
        WireClient::refuseInsideTransaction(static function () use (&$open): bool {
            return $open;
        });
        $ctx = new CallContext(self::uuid(1), self::uuid(2), ['type' => 'school', 'owner' => 'commerce', 'id' => self::uuid(9), 'purpose' => 'ai.run'], deadline: Deadline::fromRemainingMs(0));

        $r = $client->call('commerce.reservations.status', ['reservation_id' => self::uuid(3)], $ctx);
        self::assertSame([ErrorCode::Unavailable, Outcome::NotApplied, false], [$r->error, $r->outcome, $r->retryable]);
        self::assertSame([['reason' => 'wire.in_transaction']], $r->details);
        self::assertSame(0, $client->postBytes('/internal/v1/uploads/x/bytes', 'b'));
        self::assertCount(1, $mock, 'nothing was sent');

        $open = false;
        self::assertSame(204, $client->postBytes('/internal/v1/uploads/x/bytes', 'b'), 'closed transaction: the request leaves');
    }
}
