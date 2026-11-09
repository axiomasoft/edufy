<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Lifecycle;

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
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Contracts\SchoolTenantCensus;
use Platform\Infrastructure\Clients\School\HttpSchoolTenantCensus;
use Platform\Infrastructure\Lifecycle\LocalLifecycleSchoolDirectory;
use Psr\Http\Message\RequestInterface;
use ReflectionClass;
use Throwable;

/** Scripted public owner transport; no School classes, database access or proof/signing internals. */
final class SchoolTenantCensusClientTest extends ServiceTestCase
{
    private const CENSUS = '01920000-0000-7000-8000-0000000000c1';

    private const GENERATION = '01920000-0000-7000-8000-0000000000d1';

    private const A = ['id' => '01920000-0000-7000-8000-0000000000a1', 'is_active' => false];

    private const B = ['id' => '01920000-0000-7000-8000-0000000000a2', 'is_active' => true];

    private const C = ['id' => '01920000-0000-7000-8000-0000000000a3', 'is_active' => false];

    private array $requests = [];

    public function test_collect_checks_every_page_and_explicitly_revalidates_before_returning_all_tenants(): void
    {
        $first = self::page([self::A, self::B], [self::A, self::B], false, 'opaque-next');
        $last = self::page([self::C], [self::A, self::B, self::C]);
        $validation = array_replace($last, ['tenants' => []]);
        $adapter = $this->adapter([$first, $last, $validation]);

        self::assertSame(array_replace($last, ['tenants' => [self::A, self::B, self::C], 'limit' => 2]), $adapter->collect(self::CENSUS, 2));
        self::assertCount(3, $this->requests);
        $operations = [];
        foreach ($this->requests as $index => $sent) {
            self::assertSame('/internal/v1/tenants/census', $sent['path']);
            self::assertSame('Bearer '.str_repeat('a', 32), $sent['authorization']);
            $body = $sent['body'];
            self::assertSame(['cursor' => [null, 'opaque-next', 'opaque-terminal'][$index], 'limit' => 2], $body['payload']);
            self::assertSame(['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'tenants.census'], $body['scope']);
            self::assertSame(self::CENSUS, $body['correlation_id']);
            self::assertSame($index === 0 ? null : self::CENSUS, $body['causation_id']);
            self::assertNull($body['actor_credential']);
            self::assertNull($body['reason']);
            self::assertArrayNotHasKey('expected_revision', $body);
            $operations[] = $body['operation_id'];
        }
        self::assertSame(self::CENSUS, $operations[0]);
        self::assertCount(3, array_unique($operations));
    }

    public function test_empty_complete_is_success_only_after_its_own_explicit_validation_and_is_not_cached(): void
    {
        $empty = self::page([], []);
        self::assertSame('fc33a1ce3199f51d1cb3d889f232d5de1ab6a12120e760299b83e2789dcadc61', $empty['digest']);
        $adapter = $this->adapter([$empty, $empty, $empty]);
        $census = $adapter->collect(self::CENSUS);
        self::assertSame($empty + ['limit' => 1000], $census);
        self::assertCount(2, $this->requests);
        $adapter->revalidate($census);
        self::assertCount(3, $this->requests);
        self::assertSame('opaque-terminal', $this->requests[2]['body']['payload']['cursor']);
    }

    #[DataProvider('partialFailures')]
    public function test_partial_or_concurrently_changed_owner_never_returns_a_prefix_or_retries(mixed $failure): void
    {
        $adapter = $this->adapter([self::page([self::A], [self::A], false, 'opaque-next'), $failure]);
        $this->assertUnavailable(fn () => $adapter->collect(self::CENSUS, 1));
        self::assertCount(2, $this->requests);
        self::assertSame('opaque-next', $this->requests[1]['body']['payload']['cursor']);
    }

    public static function partialFailures(): iterable
    {
        foreach ([401, 403, 422, 503] as $status) {
            yield 'owner refusal '.$status => [new Response($status)];
        }
        yield 'concurrent owner committed a new generation' => [self::stale()];
        $request = new Request('POST', 'http://school.invalid/internal/v1/tenants/census');
        yield 'connection lost' => [new ConnectException('offline', $request)];
        yield 'reply lost' => [new RequestException('lost reply', $request)];
        yield 'malformed JSON' => [new Response(200, [], '{')];
        yield 'missing result' => [new Response(200, [], '{}')];
        yield 'pending' => [static fn (array $body): Response => self::response($body, self::page([self::B], [self::A, self::B]), 'pending')];
        yield 'foreign transport operation' => [static fn (array $body): Response => self::response(
            array_replace($body, ['operation_id' => self::GENERATION]), self::page([self::B], [self::A, self::B]),
        )];
    }

    #[DataProvider('invalidPages')]
    public function test_count_digest_identity_order_and_cursor_gaps_fail_closed(array $invalid): void
    {
        $adapter = $this->adapter([self::page([self::A], [self::A], false, 'opaque-next'), $invalid]);
        $this->assertUnavailable(fn () => $adapter->collect(self::CENSUS, 1));
        self::assertCount(2, $this->requests);
    }

    public static function invalidPages(): iterable
    {
        $last = self::page([self::B], [self::A, self::B]);
        foreach ([
            'census_id' => self::GENERATION,
            'generation' => self::CENSUS,
            'count' => 1,
            'digest' => str_repeat('a', 64),
            'proof' => '',
            'next_cursor' => 'unexpected-terminal-cursor',
        ] as $field => $value) {
            yield 'changed '.$field => [array_replace($last, [$field => $value])];
        }
        yield 'duplicate across pages' => [self::page([self::A], [self::A, self::A])];
        $upper = array_replace(self::A, ['id' => strtoupper(self::A['id'])]);
        yield 'case variant duplicate' => [self::page([$upper], [self::A, $upper])];
        yield 'reordered page' => [self::page([self::B, self::A], [self::A, self::B, self::A])];
        yield 'over requested limit' => [self::page([self::B, self::C], [self::A, self::B, self::C])];
        yield 'empty terminal after prefix' => [self::page([], [self::A])];
        yield 'replayed first page' => [self::page([self::A], [self::A], false, 'opaque-next')];
        yield 'advancing rows but repeated cursor' => [self::page([self::B], [self::A, self::B], false, 'opaque-next')];
        yield 'nonterminal missing cursor' => [array_replace($last, ['complete' => false])];
        yield 'nonterminal empty page' => [array_replace($last, ['complete' => false, 'tenants' => [], 'next_cursor' => 'more'])];
        yield 'string state' => [array_replace($last, ['tenants' => [array_replace(self::B, ['is_active' => 'true'])]])];
        yield 'invalid tenant id' => [array_replace($last, ['tenants' => [array_replace(self::B, ['id' => 'invalid'])]])];
        yield 'missing generation' => [array_diff_key($last, ['generation' => true])];
        yield 'foreign internal fields' => [$last + ['school_secret' => 'untrusted']];
        yield 'state changed without updating digest' => [array_replace($last, ['tenants' => [array_replace(self::B, ['is_active' => false])]])];
        yield 'regressing UUID with consistent count and digest' => [self::page([
            ['id' => '01920000-0000-7000-8000-000000000001', 'is_active' => true],
        ], [self::A, ['id' => '01920000-0000-7000-8000-000000000001', 'is_active' => true]])];
    }

    #[DataProvider('invalidValidations')]
    public function test_terminal_page_is_insufficient_when_final_proof_is_invalid_foreign_or_stale(mixed $failure): void
    {
        $adapter = $this->adapter([self::page([self::A], [self::A]), $failure]);
        $this->assertUnavailable(fn () => $adapter->collect(self::CENSUS, 1));
        self::assertCount(2, $this->requests);
        self::assertSame('opaque-terminal', $this->requests[1]['body']['payload']['cursor']);
    }

    public static function invalidValidations(): iterable
    {
        $validation = self::page([], [self::A]);
        foreach (['census_id' => self::GENERATION, 'generation' => self::CENSUS, 'count' => 0,
            'digest' => str_repeat('b', 64), 'proof' => 'foreign-proof'] as $field => $value) {
            yield 'foreign certificate '.$field => [array_replace($validation, [$field => $value])];
        }
        yield 'proof actually continues instead of validating' => [self::page([self::B], [self::A, self::B], false, 'more')];
        yield 'nonempty validation page' => [self::page([self::A], [self::A])];
        yield 'invalid owner signature' => [new Response(422)];
        yield 'foreign caller proof denied by owner' => [new Response(403)];
        yield 'owner changed after terminal page' => [self::stale()];
        yield 'owner unavailable at barrier' => [new Response(503)];
        yield 'pending validation' => [static fn (array $body): Response => self::response($body, $validation, 'pending')];
    }

    public function test_a_previously_valid_census_is_revalidated_again_and_can_become_stale(): void
    {
        $adapter = $this->adapter([self::page([self::A], [self::A]), self::page([], [self::A]), self::stale()]);
        $census = $adapter->collect(self::CENSUS, 1);
        $this->assertUnavailable(fn () => $adapter->revalidate($census), 'wire:conflict:not_applied');
        self::assertCount(3, $this->requests);
    }

    public function test_invalid_or_foreign_proof_is_opaque_and_owner_refusal_prevents_completion(): void
    {
        foreach (['tampered-signature', 'foreign-caller-proof'] as $proof) {
            $this->requests = [];
            $page = array_replace(self::page([], []), ['proof' => $proof]);
            $adapter = $this->adapter([$page, static function (array $body) use ($proof): Response {
                self::assertSame($proof, $body['payload']['cursor']);

                return new Response(422);
            }]);
            $this->assertUnavailable(fn () => $adapter->collect(self::CENSUS));
            self::assertCount(2, $this->requests);
        }
    }

    public function test_tampered_local_collections_fail_before_revalidation_io(): void
    {
        $adapter = $this->adapter([]);
        $valid = self::page([self::A, self::B], [self::A, self::B]) + ['limit' => 2];
        foreach ([
            ['count' => 1], ['digest' => str_repeat('a', 64)], ['census_id' => 'invalid'],
            ['generation' => null], ['limit' => 0], ['limit' => 1001], ['limit' => '2'],
            ['complete' => false], ['next_cursor' => 'more'], ['proof' => ''], ['proof' => str_repeat('x', 2049)],
            ['tenants' => [self::B, self::A]], ['tenants' => [self::A, self::A]],
            ['tenants' => [self::A, array_replace(self::B, ['is_active' => false])]],
            ['tenants' => ['first' => self::A, 'second' => self::B]],
        ] as $replacement) {
            $this->assertUnavailable(fn () => $adapter->revalidate(array_replace($valid, $replacement)));
        }
        self::assertSame([], $this->requests);
    }

    public function test_initial_foreign_census_and_nonzero_empty_certificate_are_rejected(): void
    {
        foreach ([array_replace(self::page([], []), ['census_id' => self::GENERATION]),
            self::page([], [self::A])] as $page) {
            $this->requests = [];
            $adapter = $this->adapter([$page]);
            $this->assertUnavailable(fn () => $adapter->collect(self::CENSUS));
            self::assertCount(1, $this->requests);
        }
    }

    public function test_missing_credentials_and_invalid_request_inputs_never_contact_the_owner(): void
    {
        $missing = new HttpSchoolTenantCensus(null);
        $this->assertUnavailable(fn () => $missing->collect(self::CENSUS), 'missing_owner_credentials');
        $this->assertUnavailable(fn () => $missing->revalidate(self::page([], []) + ['limit' => 1000]), 'missing_owner_credentials');
        $adapter = $this->adapter([]);
        foreach (['', 'invalid', strtoupper(self::CENSUS), self::CENSUS."\n"] as $id) {
            $this->assertUnavailable(fn () => $adapter->collect($id), 'invalid_census_request');
        }
        foreach ([-1, 0, 1001] as $limit) {
            $this->assertUnavailable(fn () => $adapter->collect(self::CENSUS, $limit), 'invalid_census_request');
        }
        self::assertSame([], $this->requests);
    }

    public function test_lost_initial_reply_requires_explicit_retry_with_the_original_census_identity(): void
    {
        $lost = new RequestException('lost response', new Request('POST', 'http://school.invalid'));
        $adapter = $this->adapter([$lost, self::page([], []), self::page([], [])]);
        $this->assertUnavailable(fn () => $adapter->collect(self::CENSUS), 'wire:timeout:unknown');
        self::assertCount(1, $this->requests);
        self::assertSame([], $adapter->collect(self::CENSUS)['tenants']);
        self::assertSame(self::CENSUS, $this->requests[0]['body']['operation_id']);
        self::assertSame($this->requests[0]['body'], $this->requests[1]['body']);
    }

    public function test_page_budget_is_bounded_and_never_claims_a_nonterminal_prefix_complete(): void
    {
        $rows = [];
        $replies = [];
        for ($i = 1; $i <= 100; $i++) {
            $row = ['id' => sprintf('01920000-0000-7000-8000-%012x', $i), 'is_active' => true];
            $rows[] = $row;
            $replies[] = self::page([$row], $rows, false, 'opaque-next-'.$i);
        }
        $adapter = $this->adapter($replies);
        $this->assertUnavailable(fn () => $adapter->collect(self::CENSUS, 1), 'census_page_limit_exceeded');
        self::assertCount(100, $this->requests);
    }

    public function test_terminal_page_at_the_page_budget_still_requires_one_validation_request(): void
    {
        $rows = [];
        $replies = [];
        for ($i = 1; $i <= 100; $i++) {
            $row = ['id' => sprintf('01920000-0000-7000-8000-%012x', $i), 'is_active' => $i % 2 === 0];
            $rows[] = $row;
            $replies[] = self::page([$row], $rows, $i === 100, 'opaque-next-'.$i);
        }
        $replies[] = self::page([], $rows, true, 'opaque-next-100');
        $adapter = $this->adapter($replies);
        self::assertSame($rows, $adapter->collect(self::CENSUS, 1)['tenants']);
        self::assertCount(101, $this->requests);
    }

    public function test_wire_transaction_guard_refuses_census_io_under_a_local_transaction(): void
    {
        $adapter = $this->adapter([]);
        DB::transaction(fn () => $this->assertUnavailable(fn () => $adapter->collect(self::CENSUS), 'wire:unavailable:not_applied'));
        self::assertSame([], $this->requests);
    }

    public function test_prepared_declarations_leave_credentials_grants_and_lifecycle_binding_disabled(): void
    {
        self::assertFalse(app()->bound(SchoolTenantCensus::class));
        self::assertInstanceOf(LocalLifecycleSchoolDirectory::class, app(LifecycleSchoolDirectory::class));
        self::assertSame([], config('platform.wire.credentials'));
        self::assertSame([], config('platform.wire.tenant_directory_machine_grants'));
        self::assertSame([], config('platform.wire.lifecycle_school_directory_machine_grants'));
        $root = self::repositoryRoot();
        $json = static fn (string $path): array => json_decode(file_get_contents($root.'/'.$path), true, flags: JSON_THROW_ON_ERROR);
        self::assertContains('school.tenants.census', $json('apps/platform/service.json')['consumes']['http']);
        $operations = array_column($json('contracts/school/http/v1/operations.json')['operations'], null, 'id');
        self::assertSame('contract:school.tenants.census', $operations['school.tenants.census']['implemented_in']);
        foreach (['collect', 'revalidate'] as $method) {
            self::assertContains([
                'consumer_service' => 'platform', 'consumer_module' => 'Platform',
                'port' => SchoolTenantCensus::class, 'method' => $method, 'adapter' => HttpSchoolTenantCensus::class,
            ], $operations['school.tenants.census']['ports']);
        }
        self::assertSame(['platform/Platform'], $json('contracts/school/http/v1/openapi.generated.json')['paths']['/internal/v1/tenants/census']['post']['x-edufy-consumers']);
        $methods = array_map(static fn ($method): string => $method->name, (new ReflectionClass(SchoolTenantCensus::class))->getMethods());
        sort($methods);
        self::assertSame(['collect', 'revalidate'], $methods);
    }

    private function assertUnavailable(Closure $call, ?string $reason = null): void
    {
        try {
            $call();
            self::fail('An incomplete or stale census escaped to a consumer.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('school.tenants.census', $error->operation);
            self::assertSame('school', $error->owner);
            if ($reason !== null) {
                self::assertSame($reason, $error->reason);
            }
        }
    }

    private function adapter(array $replies): HttpSchoolTenantCensus
    {
        $http = new Client(['handler' => function (RequestInterface $request) use ($replies) {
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

        return new HttpSchoolTenantCensus(new WireClient(
            new ContractCatalog(self::repositoryRoot().'/contracts'),
            new OwnerEndpoint('platform', 'school', 'http://school.invalid', str_repeat('a', 32), true),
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

    /** Public digest algorithm only; proof strings deliberately contain no owner state. */
    private static function page(array $rows, array $accumulated, bool $complete = true, ?string $proof = null): array
    {
        $digest = hash('sha256', 'school.tenants.census:v1');
        foreach ($accumulated as $row) {
            $digest = hash('sha256', $digest.':'.strtolower($row['id']).':'.($row['is_active'] ? '1' : '0'));
        }
        $proof ??= $complete ? 'opaque-terminal' : 'opaque-next';

        return ['tenants' => $rows, 'census_id' => self::CENSUS, 'generation' => self::GENERATION,
            'count' => count($accumulated), 'digest' => $digest, 'complete' => $complete,
            'next_cursor' => $complete ? null : $proof, 'proof' => $proof];
    }

    private static function response(array $body, array $page, string $status = 'done'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'operation_id' => $body['operation_id'], 'status' => $status, 'revision' => null, 'data' => ['result' => $page],
        ], JSON_THROW_ON_ERROR));
    }

    private static function stale(): Response
    {
        return new Response(409, ['Content-Type' => 'application/json'], json_encode([
            'code' => 'conflict', 'operation_id' => self::CENSUS, 'correlation_id' => self::CENSUS, 'retryable' => false,
            'outcome' => 'not_applied', 'details' => [['reason' => 'school.census_stale_restart']],
        ], JSON_THROW_ON_ERROR));
    }
}
