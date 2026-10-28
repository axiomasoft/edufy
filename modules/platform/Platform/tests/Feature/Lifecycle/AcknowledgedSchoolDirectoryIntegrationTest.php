<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Lifecycle;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Platform\Application\Erasure\SubmitErasureRequest;
use Platform\Application\Lifecycle\LifecycleCoordinator;
use Platform\Domain\Models\LifecycleCommand;
use Psr\Http\Message\RequestInterface;

/** Real owner routes and prepared consumer code; no consumer providers, bindings or purge policies are enabled. */
final class AcknowledgedSchoolDirectoryIntegrationTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const OPERATION = 'platform.lifecycle_school_directory.read';

    private array $requests = [];

    private array $responses = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'platform.wire.credentials' => array_map(static fn (string $caller): array => [
                'caller' => $caller, 'sha256' => hash('sha256', self::bearer($caller)),
                'operations' => [self::OPERATION], 'testing' => true,
            ], ['notifications', 'school']),
            'platform.wire.lifecycle_school_directory_machine_grants' => [
                'notifications' => ['school'], 'school' => ['school'],
            ],
            'platform.wire.tenant_directory_machine_grants' => [],
            'platform.wire.tenant_owners' => [],
        ]);
    }

    public static function consumers(): iterable
    {
        yield 'Notifications' => ['notifications', 'Notifications'];
        yield 'Clubs' => ['school', 'Clubs'];
    }

    #[DataProvider('consumers')]
    public function test_stable_owner_ack_is_complete_before_consumers_can_yield_or_purge(string $caller, string $module): void
    {
        $ids = self::schoolIds();
        $ack = $this->acknowledge($ids);
        $directory = $this->directory($caller, $module);
        $yielded = [];
        $purged = [];
        // A callback at the destructive boundary, without enabling a production retention policy.
        $purge = function (string $id) use (&$purged): void {
            $this->assertCount(2, $this->responses, 'Purge must wait for the terminal owner page.');
            $purged[] = $id;
        };
        foreach ($directory->schoolIds() as $id) {
            $this->assertCount(2, $this->responses, 'Even the first yielded school needs the complete ACK.');
            $yielded[] = $id;
            $purge($id);
        }

        $this->assertSame($ids, $yielded);
        $this->assertSame($ids, $purged);
        $this->assertPinnedTraversal($caller, $ack);
        foreach ($this->responses as $index => $response) {
            $this->assertSame(200, $response['status']);
            $page = $response['body']['data']['result'];
            $this->assertSame($ack, $page['acknowledgement_id']);
            $this->assertSame(1, $page['version']);
            $this->assertSame(1001, $page['total']);
            $this->assertSame($index === 0 ? 1000 : null, $page['next_offset']);
            $this->assertSame(array_slice($ids, $index * 1000, 1000), $page['school_ids']);
        }
        $this->assertSame([], config('platform.wire.tenant_directory_machine_grants'));
        $this->assertSame([], config('platform.wire.tenant_owners'));
    }

    public static function failedContinuations(): iterable
    {
        foreach (self::consumers() as $consumer => [$caller, $module]) {
            foreach (['unavailable', 'replaced', 'malformed storage', 'malformed wire', 'changed version', 'changed total', 'duplicate tail'] as $failure) {
                yield $consumer.' / '.$failure => [$caller, $module, $failure];
            }
        }
    }

    #[DataProvider('failedContinuations')]
    public function test_failed_second_page_never_yields_or_triggers_consumer_purge(string $caller, string $module, string $failure): void
    {
        $ids = self::schoolIds();
        $ack = $this->acknowledge($ids);
        $replacement = null;
        $directory = $this->directory($caller, $module, beforeRequest: function (int $index) use ($failure, $ids, $ack, &$replacement): void {
            if ($index !== 1) {
                return;
            }
            match ($failure) {
                'unavailable' => DB::table('lifecycle_directory_entries')->where('id', $ack)->update(['current' => false]),
                // A different ACK with the same IDs and request-local version must still invalidate the cursor.
                'replaced' => $replacement = $this->acknowledge($ids),
                'malformed storage' => DB::table('lifecycle_directory_entries')->where('id', $ack)->update([
                    'entry_ids' => json_encode([...array_slice($ids, 0, 1000), null], JSON_THROW_ON_ERROR),
                ]),
                'changed version' => DB::table('lifecycle_directory_entries')->where('id', $ack)->update(['version' => 2]),
                'changed total' => DB::table('lifecycle_directory_entries')->where('id', $ack)->update([
                    'entry_ids' => json_encode([...$ids, (string) Str::uuid()], JSON_THROW_ON_ERROR),
                ]),
                'duplicate tail' => DB::table('lifecycle_directory_entries')->where('id', $ack)->update([
                    'entry_ids' => json_encode([...array_slice($ids, 0, 1000), $ids[0]], JSON_THROW_ON_ERROR),
                ]),
                default => null,
            };
        }, malformedSecondResponse: $failure === 'malformed wire');

        $this->assertUnavailableBeforePurge($directory, $caller);
        $this->assertPinnedTraversal($caller, $ack);
        $this->assertSame(200, $this->responses[0]['status']);
        $this->assertCount(1000, $this->responses[0]['body']['data']['result']['school_ids']);
        if (in_array($failure, ['unavailable', 'replaced', 'malformed storage'], true)) {
            $this->assertSame(503, $this->responses[1]['status']);
            $this->assertSame('unavailable', $this->responses[1]['body']['code']);
            $this->assertArrayNotHasKey('data', $this->responses[1]['body']);
        } else {
            // The real owner ran successfully; the client must reject a damaged or inconsistent continuation too.
            $this->assertSame(200, $this->responses[1]['status']);
        }
        if ($failure === 'replaced') {
            $this->assertNotSame($ack, $replacement);
            $this->assertSame(1, (int) DB::table('lifecycle_directory_entries')->where('id', $replacement)->value('version'));
        }
    }

    public static function deniedReads(): iterable
    {
        foreach (self::consumers() as $consumer => [$caller, $module]) {
            foreach (['missing bearer' => 401, 'unknown bearer' => 401, 'operation denied' => 403,
                'missing grant' => 403, 'other caller grant' => 403, 'inventory grant only' => 403,
                'school scope' => 403, 'wrong owner' => 403, 'scope ID' => 403, 'wrong purpose' => 403, 'actor' => 403] as $failure => $status) {
                yield $consumer.' / '.$failure => [$caller, $module, $failure, $status];
            }
        }
    }

    #[DataProvider('deniedReads')]
    public function test_owner_denial_reaches_both_consumers_without_yield_or_purge(string $caller, string $module, string $failure, int $status): void
    {
        $this->acknowledge(self::schoolIds());
        if ($failure === 'operation denied') {
            config(['platform.wire.credentials' => [[
                'caller' => $caller, 'sha256' => hash('sha256', self::bearer($caller)),
                'operations' => ['platform.tenants.read'], 'testing' => true,
            ]]]);
        }
        if (in_array($failure, ['missing grant', 'other caller grant', 'inventory grant only'], true)) {
            config(['platform.wire.lifecycle_school_directory_machine_grants' => $failure === 'other caller grant'
                ? [($caller === 'school' ? 'notifications' : 'school') => ['school']] : []]);
        }
        if ($failure === 'inventory grant only') {
            config(['platform.wire.tenant_directory_machine_grants' => [$caller => ['school']]]);
        }
        $scope = match ($failure) {
            'school scope' => ['type' => 'school', 'id' => (string) Str::uuid()],
            'wrong owner' => ['owner' => 'school'],
            'scope ID' => ['id' => (string) Str::uuid()],
            'wrong purpose' => ['purpose' => 'tenants.read'],
            default => [],
        };
        $directory = $this->directory($caller, $module, scope: $scope,
            actor: $failure === 'actor' ? 'opaque-test-actor' : null,
            authorization: match ($failure) {
                'missing bearer' => '',
                'unknown bearer' => 'Bearer unknown-ack-directory-test-credential',
                default => null,
            });

        $this->assertUnavailableBeforePurge($directory, $caller);
        $this->assertCount(1, $this->requests);
        $this->assertSame($status, $this->responses[0]['status']);
        $this->assertSame($status === 401 ? 'unauthenticated' : 'forbidden', $this->responses[0]['body']['code']);
    }

    #[DataProvider('consumers')]
    public function test_empty_owner_ack_is_unavailable_and_never_becomes_an_empty_success(string $caller, string $module): void
    {
        $this->acknowledge([]);
        $this->assertUnavailableBeforePurge($this->directory($caller, $module), $caller);
        $this->assertCount(1, $this->requests);
        $this->assertSame(503, $this->responses[0]['status']);
        $this->assertSame('unavailable', $this->responses[0]['body']['code']);
        $this->assertArrayNotHasKey('data', $this->responses[0]['body']);
    }

    public function test_ai_legacy_and_ack_readers_share_the_same_current_owner_data_and_unavailability(): void
    {
        // Fixture-only approvals exercise both actual owner routes; no shipped credentials or grants change.
        config([
            'platform.wire.credentials' => [[
                'caller' => 'ai', 'sha256' => hash('sha256', self::bearer('ai')), 'testing' => true,
                'operations' => [self::OPERATION, 'platform.lifecycle_school_directory.school_ids'],
            ]],
            'platform.wire.lifecycle_school_directory_machine_grants' => ['ai' => ['school']],
        ]);
        $ids = self::schoolIds();
        $ack = $this->acknowledge($ids);
        foreach ([true, false] as $legacy) {
            $this->requests = $this->responses = [];
            $directory = $this->directory('ai', 'AiCore', legacy: $legacy);
            $schools = $directory->schoolIds();
            $this->assertCount($legacy ? 1 : 2, $this->requests, 'All owner pages precede the first consumer action.');
            $this->assertSame($ids, [...$schools], 'Both protocols preserve the same unsorted ACK school IDs.');
            if (! $legacy) {
                $this->assertPinnedTraversal('ai', $ack);
            } else {
                $this->assertSame('/internal/v1/lifecycle-school-directory/school-ids', $this->requests[0]['path']);
            }
        }
        DB::table('lifecycle_directory_entries')->where('id', $ack)->update(['current' => false]);
        foreach ([true, false] as $legacy) {
            $this->requests = $this->responses = [];
            $actedOn = [];
            try {
                foreach ($this->directory('ai', 'AiCore', legacy: $legacy)->schoolIds() as $id) {
                    $actedOn[] = $id;
                }
                $this->fail('An unavailable owner ACK must refuse both protocols.');
            } catch (CapabilityUnavailable $error) {
                $this->assertSame('platform', $error->owner);
                $this->assertSame([], $actedOn);
                $this->assertCount(1, $this->requests);
                $this->assertSame(503, $this->responses[0]['status']);
            }
        }
        $this->assertSame([], config('platform.wire.tenant_directory_machine_grants'));
        $this->assertSame([], config('platform.wire.tenant_owners'));
    }

    private function assertUnavailableBeforePurge(object $directory, string $caller): void
    {
        $yielded = [];
        $purged = [];
        $purge = static function (string $id) use (&$purged): void {
            $purged[] = $id;
        };
        try {
            foreach ($directory->schoolIds() as $id) {
                $yielded[] = $id;
                $purge($id);
            }
            $this->fail('An unavailable ACK must throw, including an empty ACK.');
        } catch (CapabilityUnavailable $error) {
            $this->assertSame('platform', $error->owner);
            $this->assertSame($caller.'.platform.lifecycle_school_directory.read', $error->operation);
            $this->assertSame([], $yielded, 'A partial ACK must not expose even the first school.');
            $this->assertSame([], $purged, 'A partial ACK must not reach a consumer purge callback.');
        }
    }

    private function assertPinnedTraversal(string $caller, string $ack): void
    {
        $this->assertCount(2, $this->requests, 'No retry, live inventory or legacy fallback.');
        foreach ($this->requests as $index => $request) {
            $this->assertSame('POST', $request['method']);
            $this->assertSame('/internal/v1/lifecycle-school-directory/read', $request['path']);
            $this->assertSame(hash('sha256', 'Bearer '.self::bearer($caller)), $request['authorization_hash']);
            $this->assertSame(['acknowledgement_id' => $index === 0 ? null : $ack,
                'offset' => $index * 1000, 'limit' => 1000], $request['body']['payload']);
            $this->assertSame(['type' => 'platform', 'owner' => 'platform', 'id' => null,
                'purpose' => 'lifecycle_school_directory.read'], $request['body']['scope']);
            $this->assertNull($request['body']['actor_credential']);
        }
    }

    private function directory(string $caller, string $module, ?Closure $beforeRequest = null,
        bool $malformedSecondResponse = false, array $scope = [], ?string $actor = null, ?string $authorization = null,
        bool $legacy = false): object
    {
        $root = dirname(base_path(), 2);
        // Load only the two prepared types, never another service's vendor, provider, ORM or composition root.
        // These are test-only source dependencies: production service dependencies and bindings stay untouched.
        require_once $root.'/modules/'.$caller.'/'.$module.'/src/Application/Ports/Platform/LifecycleSchoolDirectory.php';
        $reader = $legacy ? 'HttpLifecycleSchoolDirectory' : 'HttpAcknowledgedLifecycleSchoolDirectory';
        require_once $root.'/modules/'.$caller.'/'.$module.'/src/Infrastructure/Clients/Platform/'.$reader.'.php';
        $adapter = $module.'\\Infrastructure\\Clients\\Platform\\'.$reader;
        app()->forgetInstance(WireKernel::class);
        app()->forgetInstance(CredentialStore::class);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
        $http = new Client(['handler' => function (RequestInterface $request) use ($beforeRequest, $malformedSecondResponse, $authorization): PromiseInterface {
            $index = count($this->requests);
            $this->assertLessThan(2, $index, 'Unexpected retry or fallback request.');
            if ($beforeRequest !== null) {
                $beforeRequest($index);
            }
            $bearer = $authorization ?? $request->getHeaderLine('Authorization');
            $this->requests[] = ['method' => $request->getMethod(), 'path' => $request->getUri()->getPath(),
                'authorization_hash' => hash('sha256', $bearer),
                'body' => json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR)];
            $response = $this->call($request->getMethod(), $request->getUri()->getPath(), server: [
                'HTTP_AUTHORIZATION' => $bearer, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            ], content: (string) $request->getBody());
            $this->responses[] = ['status' => $response->getStatusCode(), 'body' => $response->json()];

            return Create::promiseFor(new Response($response->getStatusCode(), ['Content-Type' => 'application/json'],
                $malformedSecondResponse && $index === 1 ? '{' : $response->getContent()));
        }]);

        $client = new WireClient(new ContractCatalog($root.'/contracts'),
            new OwnerEndpoint($caller, 'platform', 'http://platform.invalid', self::bearer($caller), testing: true), http: $http);
        if ($legacy) {
            return new $adapter($client);
        }

        return new $adapter($client,
            static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(),
                array_replace(['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose], $scope), $actor),
        );
    }

    private function acknowledge(array $ids): string
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($ids): void {
            $request = app(SubmitErasureRequest::class)->execute(subjectUserId: (string) Str::uuid(), requestedBy: (string) Str::uuid());
            $command = LifecycleCommand::query()->where('request_id', $request->id)->where('owner', 'school')->sole();
            app(LifecycleCoordinator::class)->acknowledge(owner: 'school', commandId: $command->id,
                version: 1, disposition: 'retained', entryIds: $ids);
        });

        return DB::table('lifecycle_directory_entries')->where('current', true)->value('id');
    }

    private static function bearer(string $caller): string
    {
        return 'ack-directory-integration-test-only-'.$caller;
    }

    /** Deliberately unsorted, unique IDs require a second page at the real client page size. */
    private static function schoolIds(): array
    {
        return array_map(static fn (int $id): string => sprintf('01920000-0000-7000-8000-%012x', $id), array_reverse(range(1, 1001)));
    }
}
