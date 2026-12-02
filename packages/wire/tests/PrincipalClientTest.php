<?php

declare(strict_types=1);

namespace Edufy\Wire\Tests;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\DeferredEffect;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class PrincipalClientTest extends TestCase
{
    public function test_validate_failure_is_deny_and_is_not_cached(): void
    {
        $calls = 0;
        $mock = new MockHandler([
            new Response(403, ['Content-Type' => 'application/json'], $this->error('forbidden')),
            new Response(503, ['Content-Type' => 'application/json'], $this->error('unavailable', 'not_applied', true)),
        ]);
        $client = $this->client($mock, $calls);
        $first = $client->validate('audience', $this->context('secret-one'));
        $second = $client->validate('audience', $this->context('secret-two'));

        self::assertTrue($first->denied());
        self::assertFalse($first->unreachable);
        self::assertTrue($second->denied());
        self::assertTrue($second->unreachable);
        self::assertSame(2, $calls);
    }

    public function test_deferred_effect_validates_again_and_skips_the_effect_when_denied(): void
    {
        $ran = false;
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], $this->validated()),
            new Response(403, ['Content-Type' => 'application/json'], $this->error('forbidden')),
        ]);
        $calls = 0;
        $effect = new DeferredEffect($this->client($mock, $calls));
        $allowed = $effect->run('audience', $this->context('cred'), function () use (&$ran): string {
            $ran = true;

            return 'done';
        });
        $denied = $effect->run('audience', $this->context('cred'), function () use (&$ran): string {
            $ran = false;

            return 'again';
        });

        self::assertSame('done', $allowed);
        self::assertTrue($ran);
        self::assertTrue($denied->denied());
        self::assertSame(2, $calls);
    }

    public function test_busy_command_signals_reconciliation_without_an_automatic_retry(): void
    {
        $calls = 0;
        $mock = new MockHandler([new Response(409, ['Retry-After' => '1'], $this->error('conflict', 'unknown', true, [['reason' => 'command_in_progress']]))]);
        $wire = $this->wire($mock, $calls, 'commerce');
        $context = new CallContext(self::id(1), self::id(2), ['type' => 'platform', 'owner' => 'commerce',
            'id' => null, 'purpose' => 'reservations.release']);
        $result = $wire->call('commerce.reservations.release', ['reservation_id' => self::id(4)], $context);
        self::assertSame(ErrorCode::CommandInProgress, $result->error);
        self::assertTrue($result->retryable);
        self::assertSame(Outcome::Unknown, $result->outcome);
        self::assertTrue($result->mustReconcile());
        self::assertSame(1, $result->retryAfterSeconds);
        self::assertSame(1, $calls);
    }

    public function test_rate_limit_exposes_only_positive_representable_delay_seconds(): void
    {
        foreach (['0012', '0', '-1', '+1', '1.5', '1, 2', 'Wed, 21 Oct 2015 07:28:00 GMT', str_repeat('9', 32), ''] as $header) {
            $calls = 0;
            $mock = new MockHandler([new Response(429, ['Retry-After' => $header], $this->error('rate_limited', retryable: true))]);
            $result = $this->wire($mock, $calls, 'identity')->call('identity.principals.validate', ['audience' => 'school'], $this->context('cred'));
            self::assertSame(ErrorCode::RateLimited, $result->error);
            self::assertSame($header === '0012' ? 12 : null, $result->retryAfterSeconds);
            self::assertSame(1, $calls);
        }
    }

    private function client(MockHandler $mock, int &$calls): PrincipalClient
    {
        return new PrincipalClient($this->wire($mock, $calls, 'identity'));
    }

    private function wire(MockHandler $mock, int &$calls, string $owner): WireClient
    {
        $stack = HandlerStack::create(function ($request, array $options) use ($mock, &$calls) {
            $calls++;

            return $mock($request, $options);
        });

        $catalog = new ContractCatalog(dirname(__DIR__, 3).'/contracts');

        return new WireClient($catalog, new OwnerEndpoint('caller', $owner, 'http://'.$owner.'.test', str_repeat('k', 32), true), WireClient::BUDGETS, new Client(['handler' => $stack, 'http_errors' => false]));
    }

    private function context(string $credential): CallContext
    {
        return new CallContext(self::id(1), self::id(2), [
            'type' => 'person',
            'owner' => 'identity',
            'id' => self::id(3),
            'purpose' => 'principals.validate',
        ], $credential);
    }

    private function error(string $code, string $outcome = 'not_applied', bool $retryable = false, array $details = []): string
    {
        return json_encode([
            'code' => $code,
            'operation_id' => self::id(1),
            'correlation_id' => self::id(2),
            'retryable' => $retryable,
            'outcome' => $outcome,
            'details' => $details,
        ], JSON_THROW_ON_ERROR);
    }

    private static function id(int $n): string
    {
        return sprintf('01920000-0000-7000-8000-%012d', $n);
    }

    private function validated(): string
    {
        return json_encode([
            'operation_id' => self::id(1),
            'status' => 'done',
            'revision' => null,
            'data' => [
                'result' => [
                    'account_id' => self::id(3),
                    'session_revision' => 1,
                    'principal_revision' => 1,
                    'expires_at' => '2026-10-10T00:00:00Z',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
    }
}
