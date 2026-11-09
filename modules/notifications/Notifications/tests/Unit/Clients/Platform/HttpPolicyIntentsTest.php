<?php

declare(strict_types=1);

namespace Notifications\Tests\Unit\Clients\Platform;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Notifications\Application\Ports\Platform\PolicyIntents;
use Notifications\Infrastructure\Clients\Platform\HttpPolicyIntents;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use ReflectionClass;
use Throwable;

final class HttpPolicyIntentsTest extends ServiceTestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-0000000000a1';

    private const INTENT = '01920000-0000-7000-8000-0000000000b1';

    private const BATCH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const RECEIPT = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private array $requests = [];

    public function test_exact_machine_custody_and_current_reads_never_authorize_or_cache(): void
    {
        $inFlight = self::record();
        $completed = array_replace($inFlight, ['status' => 'completed', 'completion_receipt_hash' => self::RECEIPT]);
        $notExecuted = array_replace($completed, ['status' => 'not_executed']);
        $adapter = $this->adapter([$inFlight, $completed, $notExecuted, new Response(503)]);

        self::assertSame($inFlight, $adapter->acquire(self::SCHOOL, self::INTENT, self::BATCH));
        self::assertSame($completed, $adapter->read(self::SCHOOL, self::INTENT, self::BATCH));
        self::assertSame($notExecuted, $adapter->read(self::SCHOOL, self::INTENT, self::BATCH));
        $this->assertUnavailable(fn () => $adapter->read(self::SCHOOL, self::INTENT, self::BATCH), 'read');

        self::assertCount(4, $this->requests);
        $transportIds = [];
        foreach ($this->requests as $i => $request) {
            $method = $i === 0 ? 'acquire' : 'read';
            $body = $request['body'];
            self::assertSame('/internal/v1/policy-intents/'.$method, $request['path']);
            self::assertSame('Bearer '.str_repeat('a', 32), $request['authorization']);
            self::assertSame(['type' => 'school', 'owner' => 'platform', 'id' => self::SCHOOL, 'purpose' => 'policy_intents.'.$method], $body['scope']);
            self::assertNull($body['actor_credential']);
            self::assertNull($body['causation_id']);
            self::assertNull($body['reason']);
            $expected = ['policy_key' => 'ntf.retention_days', 'batch_hash' => self::BATCH];
            if ($method === 'acquire') {
                self::assertSame(self::INTENT, $body['operation_id']);
                self::assertNull($body['expected_revision']);
            } else {
                $expected['intent_operation_id'] = self::INTENT;
                self::assertNotSame(self::INTENT, $body['operation_id']);
                self::assertArrayNotHasKey('expected_revision', $body);
            }
            self::assertSame($expected, $body['payload']);
            $transportIds[] = $body['operation_id'];
        }
        self::assertCount(4, array_unique($transportIds));
    }

    #[DataProvider('uncertainCalls')]
    public function test_explicit_retry_and_read_keep_original_identity_after_transport_failure(string $failure, string $reason): void
    {
        $request = new Request('POST', 'http://platform.invalid/internal/v1/policy-intents/acquire');
        $error = $failure === 'connect' ? new ConnectException('unreachable', $request) : new RequestException('lost reply', $request);
        $adapter = $this->adapter([$error, self::record(), self::record()]);
        $this->assertUnavailable(fn () => $adapter->acquire(self::SCHOOL, self::INTENT, self::BATCH), 'acquire', $reason);
        self::assertCount(1, $this->requests, 'An unknown result must not automatically reacquire or release custody.');
        self::assertSame(self::record(), $adapter->acquire(self::SCHOOL, self::INTENT, self::BATCH));
        self::assertSame(self::record(), $adapter->read(self::SCHOOL, self::INTENT, self::BATCH));
        self::assertCount(3, $this->requests);
        foreach (array_slice($this->requests, 0, 2) as $sent) {
            self::assertSame(self::INTENT, $sent['body']['operation_id']);
            self::assertSame(self::BATCH, $sent['body']['payload']['batch_hash']);
            self::assertSame(self::SCHOOL, $sent['body']['scope']['id']);
        }
        self::assertSame(self::INTENT, $this->requests[2]['body']['payload']['intent_operation_id']);
        self::assertNotSame(self::INTENT, $this->requests[2]['body']['operation_id']);
    }

    public static function uncertainCalls(): iterable
    {
        yield 'lost response is unknown' => ['timeout', 'wire:timeout:unknown'];
        yield 'connect failure is not applied' => ['connect', 'wire:unavailable:not_applied'];
    }

    #[DataProvider('invalidResponses')]
    public function test_incomplete_foreign_pending_and_malformed_responses_fail_closed(mixed $reply): void
    {
        $adapter = $this->adapter([$reply, $reply]);
        foreach (['acquire', 'read'] as $method) {
            $this->assertUnavailable(fn () => $adapter->$method(self::SCHOOL, self::INTENT, self::BATCH), $method);
        }
        self::assertCount(2, $this->requests);
    }

    public static function invalidResponses(): iterable
    {
        $valid = self::record();
        foreach ([
            'intent_operation_id' => '01920000-0000-7000-8000-0000000000b2',
            'school_id' => '01920000-0000-7000-8000-0000000000a2',
            'caller_service' => 'foreign',
            'policy_key' => 'foreign.retention_days',
            'batch_hash' => str_repeat('c', 64),
        ] as $field => $foreign) {
            yield 'foreign '.$field => [array_replace($valid, [$field => $foreign])];
        }
        foreach (array_keys($valid) as $field) {
            yield 'missing '.$field => [array_diff_key($valid, [$field => true])];
        }
        yield 'unscoped school' => [array_replace($valid, ['school_id' => null])];
        yield 'legacy caller' => [array_replace($valid, ['caller_service' => null])];
        yield 'uppercase intent' => [array_replace($valid, ['intent_operation_id' => strtoupper(self::INTENT)])];
        yield 'uppercase school' => [array_replace($valid, ['school_id' => strtoupper(self::SCHOOL)])];
        yield 'uppercase digest' => [array_replace($valid, ['batch_hash' => strtoupper(self::BATCH)])];
        yield 'internal guards leaked' => [$valid + ['guards' => ['level:platform']]];
        foreach ([0, -1, '365', true, null] as $i => $days) {
            yield 'invalid days '.$i => [array_replace($valid, ['retention_days' => $days])];
        }
        yield 'unknown intent status' => [array_replace($valid, ['status' => 'pending'])];
        yield 'receipt while in flight' => [array_replace($valid, ['completion_receipt_hash' => self::RECEIPT])];
        foreach (['completed', 'not_executed'] as $status) {
            yield $status.' without receipt' => [array_replace($valid, ['status' => $status])];
            yield $status.' with malformed receipt' => [array_replace($valid, ['status' => $status, 'completion_receipt_hash' => 'bad'])];
        }
        yield 'pending protocol result' => [static fn (array $request): Response => self::response($request, $valid, 'pending')];
        yield 'foreign transport operation' => [static fn (array $request): Response => self::response(array_replace($request, ['operation_id' => '01920000-0000-7000-8000-0000000000b3']), $valid)];
        yield 'malformed JSON' => [new Response(200, [], '{')];
        yield 'empty result' => [new Response(200, [], '{}')];
        yield 'missing result wrapper' => [static fn (array $request): Response => new Response(200, [], json_encode([
            'operation_id' => $request['operation_id'], 'status' => 'done', 'revision' => null, 'data' => $valid,
        ], JSON_THROW_ON_ERROR))];
        foreach ([401, 403, 404, 409, 503] as $status) {
            yield 'owner refusal '.$status => [new Response($status)];
        }
    }

    public function test_missing_credentials_and_noncanonical_identity_never_send(): void
    {
        $adapter = $this->adapter([]);
        $missing = new HttpPolicyIntents(null);
        foreach (['acquire', 'read'] as $method) {
            $this->assertUnavailable(fn () => $missing->$method(self::SCHOOL, self::INTENT, self::BATCH), $method, 'missing_owner_credentials');
            foreach ([
                ['', self::INTENT, self::BATCH],
                ['platform', self::INTENT, self::BATCH],
                [strtoupper(self::SCHOOL), self::INTENT, self::BATCH],
                [self::SCHOOL, '', self::BATCH],
                [self::SCHOOL, strtoupper(self::INTENT), self::BATCH],
                [self::SCHOOL, self::INTENT, ''],
                [self::SCHOOL, self::INTENT, strtoupper(self::BATCH)],
                [self::SCHOOL, self::INTENT, self::BATCH."\n"],
            ] as $identity) {
                $this->assertUnavailable(fn () => $adapter->$method(...$identity), $method, 'invalid_intent_identity');
            }
        }
        self::assertSame([], $this->requests);
    }

    public function test_prepared_port_is_unbound_and_exposes_only_acquire_and_read(): void
    {
        self::assertFalse($this->app->bound(PolicyIntents::class));
        $methods = array_map(static fn ($method): string => $method->name, (new ReflectionClass(PolicyIntents::class))->getMethods());
        sort($methods);
        self::assertSame(['acquire', 'read'], $methods);
    }

    public function test_prepared_declarations_and_errors_name_exact_owner_operations_without_activation(): void
    {
        $root = self::repositoryRoot();
        $json = static fn (string $path): array => json_decode(file_get_contents($root.'/'.$path), true, flags: JSON_THROW_ON_ERROR);
        $owner = $json('apps/platform/service.json');
        $consumer = $json('apps/notifications/service.json');
        $operations = array_column($json('contracts/platform/http/v1/operations.json')['operations'], null, 'id');
        $openapi = $json('contracts/platform/http/v1/openapi.generated.json');
        $capabilities = $json('apps/notifications/bootstrap/catalog/capabilities.json')['capabilities'];
        $adapter = new HttpPolicyIntents(null);

        self::assertFalse($this->app->bound(PolicyIntents::class));
        $expectedCalls = [];
        foreach (['acquire', 'read'] as $method) {
            $operation = 'platform.policy_intents.'.$method;
            $expectedCalls[] = $operation;
            self::assertContains($operation, $owner['provides']['http']);
            self::assertContains($operation, $consumer['consumes']['http']);
            self::assertContains([
                'consumer_service' => 'notifications',
                'consumer_module' => 'Notifications',
                'port' => PolicyIntents::class,
                'method' => $method,
                'adapter' => HttpPolicyIntents::class,
            ], $operations[$operation]['ports']);
            self::assertSame(
                ['files/Files', 'notifications/Notifications'],
                $openapi['paths'][$operations[$operation]['path']]['post']['x-edufy-consumers'],
            );
            self::assertArrayNotHasKey($operation, $capabilities);
            $this->assertUnavailable(fn () => $adapter->$method(self::SCHOOL, self::INTENT, self::BATCH), $method, 'missing_owner_credentials');
        }

        $source = file_get_contents((new ReflectionClass(HttpPolicyIntents::class))->getFileName());
        preg_match_all("/->call\\('([^']+)',/", $source, $matches);
        sort($matches[1]);
        self::assertSame($expectedCalls, $matches[1], 'Both Wire calls must use complete literal owner operation identifiers.');
    }

    private function assertUnavailable(Closure $call, string $method, ?string $reason = null): void
    {
        try {
            $call();
            self::fail('Unavailable custody supplied data to a consumer.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('platform.policy_intents.'.$method, $error->operation);
            self::assertSame('platform', $error->owner);
            if ($reason !== null) {
                self::assertSame($reason, $error->reason);
            }
        }
    }

    /** Mock only transport: the real Wire client validates both request and response schemas. */
    private function adapter(array $replies): HttpPolicyIntents
    {
        $dir = self::repositoryRoot();
        $http = new Client(['handler' => function (RequestInterface $request) use ($replies): PromiseInterface {
            $index = count($this->requests);
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->requests[] = ['path' => $request->getUri()->getPath(), 'body' => $body, 'authorization' => $request->getHeaderLine('Authorization')];
            self::assertArrayHasKey($index, $replies, 'Unexpected extra owner request.');
            $reply = $replies[$index];
            if ($reply instanceof Throwable) {
                throw $reply;
            }
            if ($reply instanceof Closure) {
                $reply = $reply($body);
            }

            return Create::promiseFor($reply instanceof Response ? $reply : self::response($body, $reply));
        }]);

        return new HttpPolicyIntents(new WireClient(
            new ContractCatalog($dir.'/contracts'),
            new OwnerEndpoint('notifications', 'platform', 'http://platform.invalid', str_repeat('a', 32), true),
            http: $http,
        ));
    }

    private static function repositoryRoot(): string
    {
        for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
            if (is_dir($dir.'/contracts/_shared')) {
                return $dir;
            }
        }
        self::fail('Repository contracts are missing.');
    }

    private static function record(): array
    {
        return [
            'intent_operation_id' => self::INTENT, 'school_id' => self::SCHOOL, 'caller_service' => 'notifications',
            'policy_key' => 'ntf.retention_days', 'batch_hash' => self::BATCH, 'retention_days' => 365,
            'status' => 'in_flight', 'completion_receipt_hash' => null,
        ];
    }

    private static function response(array $request, array $record, string $status = 'done'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'operation_id' => $request['operation_id'], 'status' => $status, 'revision' => null, 'data' => ['result' => $record],
        ], JSON_THROW_ON_ERROR));
    }
}
