<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit\Clients\Platform;

use AiCore\Application\Ports\Platform\LifecycleSchoolDirectory;
use AiCore\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory;
use AiCore\Infrastructure\Clients\Platform\HttpLifecycleSchoolDirectory;
use AiCore\Infrastructure\Unavailable\PlatformLifecycleSchoolDirectory;
use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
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
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Throwable;

final class HttpAcknowledgedLifecycleSchoolDirectoryTest extends ServiceTestCase
{
    private const ACK = '01920000-0000-7000-8000-000000000001';

    private const OTHER_ACK = '01920000-0000-7000-8000-000000000002';

    private array $requests = [];

    public function test_buffers_the_full_ack_before_first_action_and_pins_ai_machine_requests(): void
    {
        $ids = array_map(self::school(...), array_reverse(range(1, 1001)));
        $directory = $this->directory([
            self::page(array_slice($ids, 0, 1000), 1000, 1001),
            self::page(array_slice($ids, 1000), null, 1001),
        ]);
        $schools = $directory->schoolIds();
        $this->assertCount(2, $this->requests);
        $this->assertSame($ids, [...$schools]);
        foreach ($schools as $id) {
            $this->assertCount(2, $this->requests, 'Even a caller stopping at its first school must have a complete ACK.');
            $this->assertSame($ids[0], $id);
            break;
        }

        foreach ($this->requests as $index => $request) {
            $this->assertSame('/internal/v1/lifecycle-school-directory/read', $request['path']);
            $this->assertSame([
                'acknowledgement_id' => $index === 0 ? null : self::ACK,
                'offset' => $index === 0 ? 0 : 1000,
                'limit' => 1000,
            ], $request['body']['payload']);
            $this->assertSame([
                'type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => 'lifecycle_school_directory.read',
            ], $request['body']['scope']);
            $this->assertNull($request['body']['actor_credential']);
        }
    }

    #[DataProvider('invalidTraversals')]
    public function test_invalid_traversals_cannot_supply_even_one_school(array $pages, int $calls): void
    {
        $this->assertUnavailableBeforeAction($this->directory($pages));
        $this->assertCount($calls, $this->requests);
        foreach ($this->requests as $request) {
            $this->assertSame('/internal/v1/lifecycle-school-directory/read', $request['path'], 'No tenant inventory or legacy directory fallback.');
        }
    }

    public static function invalidTraversals(): iterable
    {
        $first = self::page([self::school(1)], 1, 2);
        $last = self::page([self::school(2)], null, 2);
        yield 'foreign ACK with the same request-local version' => [[$first, array_replace($last, ['acknowledgement_id' => self::OTHER_ACK])], 2];
        yield 'changed version' => [[$first, array_replace($last, ['version' => 2])], 2];
        yield 'changed total' => [[$first, array_replace($last, ['total' => 3])], 2];
        yield 'duplicate across pages' => [[$first, self::page([self::school(1)], null, 2)], 2];
        yield 'duplicate within a page' => [[self::page([self::school(1), self::school(1)], null, 2)], 1];
        yield 'duplicate UUID with different case' => [[self::page([self::school(10), strtoupper(self::school(10))], null, 2)], 1];
        yield 'foreign tail exceeds acknowledged total' => [[$first, self::page([self::school(2), self::school(3)], null, 2)], 2];
        yield 'premature terminal cursor' => [[array_replace($first, ['next_offset' => null])], 1];
        yield 'cursor skips a school' => [[array_replace($first, ['next_offset' => 2])], 1];
        yield 'cursor repeats first offset' => [[array_replace($first, ['next_offset' => 0])], 1];
        yield 'cursor cycles on a later page' => [[array_replace($first, ['total' => 3]), array_replace($last, ['total' => 3, 'next_offset' => 1])], 2];
        yield 'cursor continues beyond total' => [[$first, array_replace($last, ['next_offset' => 2])], 2];
        yield 'cursor has wrong type' => [[array_replace($first, ['next_offset' => '1'])], 1];
        yield 'empty successful ACK' => [[self::page([], null, 0)], 1];
        yield 'empty continuation' => [[$first, self::page([], null, 2)], 2];
        yield 'malformed tail' => [[$first, self::page([null], null, 2)], 2];
        yield 'empty string tail' => [[$first, self::page([''], null, 2)], 2];
        yield 'object instead of ID list' => [[self::page(['school' => self::school(1)])], 1];
        yield 'legacy school list is not an ACK page' => [[[self::school(1)]], 1];
        yield 'invalid ACK identity' => [[array_replace($first, ['acknowledgement_id' => 'invalid'])], 1];
        yield 'missing identity' => [[array_diff_key($first, ['acknowledgement_id' => true])], 1];
        yield 'missing terminal cursor' => [[array_diff_key(self::page([self::school(1)]), ['next_offset' => true])], 1];
        yield 'invalid version' => [[array_replace($first, ['version' => 0])], 1];
        yield 'invalid total' => [[array_replace($first, ['total' => '2'])], 1];
        yield 'buffer cap exceeded' => [[array_replace($first, ['total' => 100001])], 1];
        yield 'oversized page' => [[self::page(array_map(self::school(...), range(1, 1001)), null, 1001)], 1];
        yield 'pending first page' => [[static fn (array $request): Response => self::response($request, $first, 'pending')], 1];
        yield 'pending continuation' => [[$first, static fn (array $request): Response => self::response($request, $last, 'pending')], 2];
        yield 'unknown continuation status' => [[$first, static fn (array $request): Response => self::response($request, $last, 'unknown')], 2];
        yield 'malformed JSON continuation' => [[$first, new Response(200, [], '{')], 2];
        foreach ([
            'missing or stale ACK' => 503, 'expired ACK' => 410, 'denied grant' => 403, 'missing credential' => 401,
        ] as $reason => $status) {
            yield $reason.' at start' => [[new Response($status)], 1];
            yield $reason.' on continuation' => [[$first, new Response($status)], 2];
        }
        $request = new Request('POST', 'http://platform.invalid/internal/v1/lifecycle-school-directory/read');
        yield 'connect failure' => [[new ConnectException('unreachable', $request)], 1];
        yield 'timeout on continuation' => [[$first, new RequestException('timeout', $request)], 2];
    }

    public function test_page_budget_refuses_a_nonterminating_traversal_without_yielding(): void
    {
        $pages = [];
        foreach (range(1, 101) as $number) {
            $pages[] = self::page([self::school($number)], $number < 101 ? $number : null, 101);
        }
        $this->assertUnavailableBeforeAction($this->directory($pages));
        $this->assertCount(100, $this->requests);
    }

    public function test_terminal_page_at_the_page_budget_is_complete(): void
    {
        $pages = [];
        $ids = array_map(self::school(...), range(1, 100));
        foreach ($ids as $index => $id) {
            $pages[] = self::page([$id], $index === 99 ? null : $index + 1, 100);
        }

        $this->assertSame($ids, [...$this->directory($pages)->schoolIds()]);
        $this->assertCount(100, $this->requests);
    }

    public function test_does_not_cache_a_previous_ack_when_it_is_no_longer_available(): void
    {
        $directory = $this->directory([self::page([self::school(1)]), new Response(503)]);
        $this->assertSame([self::school(1)], [...$directory->schoolIds()]);
        $this->assertUnavailableBeforeAction($directory);
        $this->assertCount(2, $this->requests);
        foreach ($this->requests as $request) {
            $this->assertNull($request['body']['payload']['acknowledgement_id']);
            $this->assertSame(0, $request['body']['payload']['offset']);
        }
    }

    public function test_preparation_preserves_unavailable_and_configured_legacy_runtime_bindings(): void
    {
        foreach (['AI_PLATFORM_URL', 'AI_PLATFORM_CREDENTIAL', 'EDUFY_WIRE_CONTRACTS'] as $name) {
            $saved = getenv($name);
            $this->beforeApplicationDestroyed(static fn () => putenv($saved === false ? $name : $name.'='.$saved));
        }
        putenv('AI_PLATFORM_URL');
        putenv('AI_PLATFORM_CREDENTIAL');
        $this->assertInstanceOf(PlatformLifecycleSchoolDirectory::class, $this->app->make(LifecycleSchoolDirectory::class));

        putenv('AI_PLATFORM_URL=https://platform.invalid');
        putenv('AI_PLATFORM_CREDENTIAL='.str_repeat('a', 32));
        putenv('EDUFY_WIRE_CONTRACTS='.dirname(base_path(), 2).'/contracts');
        $this->assertInstanceOf(HttpLifecycleSchoolDirectory::class, $this->app->make(LifecycleSchoolDirectory::class));
    }

    public function test_ack_contract_is_declared_additively_for_the_prepared_ai_consumer(): void
    {
        $service = json_decode(file_get_contents(base_path('service.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertContains('platform.lifecycle_school_directory.read', $service['consumes']['http']);
        $this->assertContains('platform.lifecycle_school_directory.school_ids', $service['consumes']['http']);
        $this->assertCount(count(array_unique($service['consumes']['http'])), $service['consumes']['http']);
        $catalog = json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/platform/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
        $operations = array_column($catalog['operations'], null, 'id');
        $this->assertContains([
            'consumer_service' => 'ai', 'consumer_module' => 'AiCore',
            'port' => LifecycleSchoolDirectory::class, 'method' => 'schoolIds',
            'adapter' => HttpAcknowledgedLifecycleSchoolDirectory::class,
        ], $operations['platform.lifecycle_school_directory.read']['ports']);
        $this->assertSame('draft', $operations['platform.lifecycle_school_directory.read']['status']);
    }

    public function test_ack_binding_defaults_off_and_preserves_both_existing_runtime_paths(): void
    {
        $this->configureAckBinding();
        $defaults = require dirname(__DIR__, 4).'/config/lifecycle-school-directory.php';
        $this->assertFalse($defaults['enabled']);
        $this->assertNull($defaults['url']);
        $this->assertNull($defaults['credential']['secret']);
        $root = dirname(__DIR__, 7);
        foreach (['architecture/manifests/capabilities.json', 'apps/ai/bootstrap/catalog/capabilities.json'] as $path) {
            $catalog = json_decode(file_get_contents($root.'/'.$path), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(false, $catalog['capabilities']['ai.platform.lifecycle_school_directory.read']['available']);
            $this->assertSame('ai', $catalog['capabilities']['ai.platform.lifecycle_school_directory.read']['owner']);
        }
        config(['aicore.lifecycle_school_directory.enabled' => false]);
        foreach (['testing', 'production', 'staging'] as $environment) {
            $this->app->instance('env', $environment);
            $this->assertInstanceOf(HttpLifecycleSchoolDirectory::class, $this->app->make(LifecycleSchoolDirectory::class));
            putenv('AI_PLATFORM_CREDENTIAL');
            $this->assertInstanceOf(PlatformLifecycleSchoolDirectory::class, $this->app->make(LifecycleSchoolDirectory::class));
            putenv('AI_PLATFORM_CREDENTIAL='.str_repeat('l', 40));
        }
    }

    public function test_ack_binding_requires_exact_available_ai_owned_operation_approval(): void
    {
        $this->configureAckBinding();
        $this->ackBindingRefuses('not_in_service_catalog');
        foreach ([false, null, 1, 'true'] as $available) {
            $this->ackApproval(['available' => $available, 'owner' => 'ai', 'reason' => 'fixture_not_approved']);
            $this->ackBindingRefuses('fixture_not_approved');
        }
        foreach (['platform', 'school', null] as $owner) {
            $this->ackApproval(['available' => true, 'owner' => $owner]);
            $this->ackBindingRefuses('ack_directory_approval_owner_mismatch');
        }
    }

    public function test_ack_binding_rejects_incomplete_or_reused_credentials_without_legacy_fallback(): void
    {
        $this->configureAckBinding();
        $this->ackApproval(['available' => true, 'owner' => 'ai']);
        $configuration = config('aicore.lifecycle_school_directory');
        foreach ([
            'enabled' => [null, 'true', 1, 'false'],
            'url' => [null, '', 'invalid', 'ftp://platform.invalid', 'https://user:pass@platform.invalid',
                'https://platform.invalid?credential=hidden', 'https://platform.invalid#fragment', "https://platform.invalid\n"],
            'credential' => [null, [], 'invalid'],
            'credential.secret' => [null, '', 'short', str_repeat(' ', 40), str_repeat('a', 31),
                ' '.str_repeat('a', 40), str_repeat('a', 40).' ', str_repeat('a', 40)."\n",
                str_repeat('a', 40)."\r\nX-Test: injected", str_repeat('a', 40)."\0", str_repeat('l', 40)],
            'credential.caller' => [null, 'school', 'AI'],
            'credential.owner' => [null, 'commerce'],
            'credential.operations' => [null, [], ['*'], ['platform.lifecycle_school_directory.school_ids'],
                ['platform.lifecycle_school_directory.read', 'platform.tenants.read'],
                ['platform.lifecycle_school_directory.read', 'platform.lifecycle_school_directory.read'],
                ['operation' => 'platform.lifecycle_school_directory.read']],
        ] as $field => $values) {
            foreach ($values as $value) {
                config(['aicore.lifecycle_school_directory' => $configuration]);
                config(['aicore.lifecycle_school_directory.'.$field => $value]);
                $this->ackBindingRefuses('ack_directory_configuration_incomplete');
            }
        }
        $this->assertSame([], $this->requests);
    }

    public function test_ack_binding_cannot_activate_outside_local_or_testing_even_when_approved(): void
    {
        $this->configureAckBinding();
        $this->ackApproval(['available' => true, 'owner' => 'ai']);
        foreach (['production', 'staging', 'preview', 'Local'] as $environment) {
            $this->app->instance('env', $environment);
            $this->ackBindingRefuses('p46_acceptance_required');
        }
        $this->assertSame([], $this->requests);
    }

    public function test_ack_binding_uses_only_the_dedicated_machine_transport_and_buffers_before_first_action(): void
    {
        $this->configureAckBinding();
        $this->ackApproval(['available' => true, 'owner' => 'ai']);
        $ids = array_map(self::school(...), array_reverse(range(1, 1001)));
        foreach (['local', 'testing'] as $environment) {
            $this->app->instance('env', $environment);
            $this->requests = [];
            $this->ackBindingTransport([self::page(array_slice($ids, 0, 1000), 1000, 1001), self::page([$ids[1000]], null, 1001)]);
            $directory = $this->app->make(LifecycleSchoolDirectory::class);
            $this->assertInstanceOf(HttpAcknowledgedLifecycleSchoolDirectory::class, $directory);
            $schools = $directory->schoolIds();
            $this->assertIsArray($schools);
            $this->assertCount(2, $this->requests);
            $this->assertSame($ids, $schools);
            foreach ($this->requests as $index => $request) {
                $this->assertSame('ack-platform.invalid', $request['host']);
                $this->assertSame('Bearer '.str_repeat('a', 40), $request['authorization']);
                $this->assertSame('/internal/v1/lifecycle-school-directory/read', $request['path']);
                $this->assertSame(['acknowledgement_id' => $index === 0 ? null : self::ACK,
                    'offset' => $index * 1000, 'limit' => 1000], $request['body']['payload']);
                $this->assertSame(['type' => 'platform', 'owner' => 'platform', 'id' => null,
                    'purpose' => 'lifecycle_school_directory.read'], $request['body']['scope']);
                $this->assertNull($request['body']['actor_credential']);
            }
        }
    }

    public function test_ack_binding_refuses_owner_denials_incomplete_pages_and_buffer_overflow_without_yielding(): void
    {
        $this->configureAckBinding();
        $this->ackApproval(['available' => true, 'owner' => 'ai']);
        $first = self::page([self::school(1)], 1, 2);
        foreach ([
            [self::page([self::school(1)], null, 100001)],
            [$first, array_replace(self::page([self::school(2)], null, 2), ['acknowledgement_id' => self::OTHER_ACK])],
            [$first, new Response(401)], [$first, new Response(403)], [$first, new Response(503)],
            [$first, self::page([], null, 2)],
        ] as $pages) {
            $this->requests = [];
            $this->ackBindingTransport($pages);
            $this->assertUnavailableBeforeAction($this->app->make(LifecycleSchoolDirectory::class));
            $this->assertCount(count($pages), $this->requests);
            foreach ($this->requests as $request) {
                $this->assertSame('/internal/v1/lifecycle-school-directory/read', $request['path']);
            }
        }
    }

    public function test_ack_binding_uses_the_chassis_transaction_guard_on_every_page(): void
    {
        $this->configureAckBinding();
        $this->ackApproval(['available' => true, 'owner' => 'ai']);
        $level = 0;
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('transactionLevel')->andReturnUsing(static function () use (&$level): int {
            return $level;
        });
        $connection->shouldReceive('disconnect')->andReturnNull();
        $manager = Mockery::mock(DatabaseManager::class);
        $manager->shouldReceive('getConnections')->andReturn(['ack_fixture' => $connection]);
        $this->app->instance('db', $manager);
        foreach ([true, false] as $alreadyOpen) {
            $this->requests = [];
            $level = $alreadyOpen ? 1 : 0;
            $this->ackBindingTransport([static function (array $request) use (&$level): Response {
                $level = 1;

                return self::response($request, self::page([self::school(1)], 1, 2));
            }]);
            $this->assertUnavailableBeforeAction($this->app->make(LifecycleSchoolDirectory::class));
            $this->assertCount($alreadyOpen ? 0 : 1, $this->requests);
        }
    }

    private function configureAckBinding(): void
    {
        $basePath = $this->app->basePath();
        $this->beforeApplicationDestroyed(fn () => $this->app->setBasePath($basePath));
        foreach (['AI_PLATFORM_URL', 'AI_PLATFORM_CREDENTIAL', 'EDUFY_WIRE_CONTRACTS',
            'AI_PLATFORM_ACK_DIRECTORY_ENABLED', 'AI_PLATFORM_ACK_DIRECTORY_URL', 'AI_PLATFORM_ACK_DIRECTORY_CREDENTIAL'] as $name) {
            $saved = getenv($name);
            $this->beforeApplicationDestroyed(static fn () => putenv($saved === false ? $name : $name.'='.$saved));
            putenv($name);
        }
        putenv('AI_PLATFORM_URL=https://legacy-platform.invalid');
        putenv('AI_PLATFORM_CREDENTIAL='.str_repeat('l', 40));
        putenv('EDUFY_WIRE_CONTRACTS='.dirname($basePath, 2).'/contracts');
        config(['aicore.lifecycle_school_directory' => require dirname(__DIR__, 4).'/config/lifecycle-school-directory.php']);
        config(['aicore.lifecycle_school_directory.enabled' => true,
            'aicore.lifecycle_school_directory.url' => 'https://ack-platform.invalid',
            'aicore.lifecycle_school_directory.credential.secret' => str_repeat('a', 40)]);
        $this->ackApproval(null);
    }

    private function ackApproval(?array $entry): void
    {
        $fixture = storage_path('ack-directory-fixture');
        $directory = $fixture.'/bootstrap/catalog';
        if (! is_dir($directory)) {
            mkdir($directory, 0o700, true);
        }
        file_put_contents($directory.'/capabilities.json', json_encode(['capabilities' => $entry === null ? [] : [
            'ai.platform.lifecycle_school_directory.read' => $entry,
        ]], JSON_THROW_ON_ERROR));
        $this->app->setBasePath($fixture);
    }

    private function ackBindingRefuses(string $reason): void
    {
        try {
            $this->app->make(LifecycleSchoolDirectory::class);
            $this->fail('The ACK opt-in must refuse before transport creation.');
        } catch (CapabilityUnavailable $error) {
            $this->assertSame('ai.platform.lifecycle_school_directory.read', $error->operation);
            $this->assertSame($reason, $error->reason);
        }
    }

    private function ackBindingTransport(array $pages): void
    {
        $this->app->bind(WireClient::class, function ($app, array $parameters) use ($pages): WireClient {
            return new WireClient($parameters['catalog'], $parameters['endpoint'], http: new Client([
                'handler' => function (RequestInterface $request) use ($pages): PromiseInterface {
                    $index = count($this->requests);
                    $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                    $this->requests[] = ['path' => $request->getUri()->getPath(), 'body' => $body,
                        'host' => $request->getUri()->getHost(), 'authorization' => $request->getHeaderLine('Authorization')];
                    $this->assertArrayHasKey($index, $pages, 'Unexpected retry or fallback request.');
                    $reply = $pages[$index];
                    if ($reply instanceof Closure) {
                        $reply = $reply($body);
                    }

                    return Create::promiseFor($reply instanceof Response ? $reply : self::response($body, $reply));
                },
            ]));
        });
    }

    private function assertUnavailableBeforeAction(HttpAcknowledgedLifecycleSchoolDirectory $directory): void
    {
        $actedOn = [];
        try {
            foreach ($directory->schoolIds() as $id) {
                $actedOn[] = $id;
            }
            $this->fail('An incomplete or invalid ACK supplied schools for consumer actions.');
        } catch (CapabilityUnavailable $error) {
            $this->assertSame([], $actedOn);
            $this->assertSame('platform', $error->owner);
            $this->assertSame('ai.platform.lifecycle_school_directory.read', $error->operation);
        }
    }

    /** Script only the HTTP transport; WireClient still validates the actual owner contract. */
    private function directory(array $pages): HttpAcknowledgedLifecycleSchoolDirectory
    {
        for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
            if (is_dir($dir.'/contracts/_shared')) {
                break;
            }
        }
        $http = new Client(['handler' => function (RequestInterface $request) use ($pages): PromiseInterface {
            $index = count($this->requests);
            $envelope = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->requests[] = ['path' => $request->getUri()->getPath(), 'body' => $envelope];
            $this->assertArrayHasKey($index, $pages, 'Unexpected extra owner request.');
            $reply = $pages[$index];
            if ($reply instanceof Throwable) {
                throw $reply;
            }
            if ($reply instanceof Closure) {
                $reply = $reply($envelope);
            }

            return Create::promiseFor($reply instanceof Response ? $reply : self::response($envelope, $reply));
        }]);

        return new HttpAcknowledgedLifecycleSchoolDirectory(
            new WireClient(new ContractCatalog($dir.'/contracts'), new OwnerEndpoint('ai', 'platform', 'http://platform.invalid', str_repeat('a', 32), true), http: $http),
            static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
                'type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose,
            ]),
        );
    }

    private static function page(array $ids, ?int $next = null, int $total = 1): array
    {
        return ['acknowledgement_id' => self::ACK, 'version' => 1, 'total' => $total, 'school_ids' => $ids, 'next_offset' => $next];
    }

    private static function school(int $number): string
    {
        return sprintf('01920000-0000-7000-8000-%012x', $number);
    }

    private static function response(array $request, array $page, string $status = 'done'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'operation_id' => $request['operation_id'], 'status' => $status, 'revision' => null, 'data' => ['result' => $page],
        ], JSON_THROW_ON_ERROR));
    }
}
