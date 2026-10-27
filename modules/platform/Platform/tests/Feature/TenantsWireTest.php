<?php

declare(strict_types=1);

namespace Platform\Tests\Feature;

use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Platform\Infrastructure\Clients\Owners\HttpTenantPageReader;
use Psr\Http\Message\RequestInterface;

final class TenantsWireTest extends ServiceTestCase
{
    private const BEARER = 'platform-tenants-wire-test-secret-000001';

    private const ID = '01920000-0000-7000-8000-000000000003';

    private array $sent = [];

    private string $mode = 'success';

    protected function setUp(): void
    {
        parent::setUp();
        config(['platform.wire.credentials' => [[
            'caller' => 'ai', 'sha256' => hash('sha256', self::BEARER),
            'operations' => ['platform.tenants.read'], 'testing' => true,
        ]], 'platform.wire.tenant_directory_machine_grants' => ['ai' => ['school', 'ministry']],
            'platform.wire.tenant_owners' => array_fill_keys(['school', 'government'], [
                'url' => 'http://tenant-owner.invalid', 'credential' => str_repeat('o', 32), 'testing' => true,
            ])]);
        $mock = new MockHandler;
        // Refill the queue so each page/failure has a response bound to the actual outgoing operation ID.
        $client = new Client(['handler' => function (RequestInterface $request, array $options) use ($mock) {
            $this->sent[] = ['body' => json_decode((string) $request->getBody(), true), 'request' => $request];
            $mock->append(fn () => $this->reply($request));

            return $mock($request, $options);
        }]);
        app()->instance(HttpTenantPageReader::class, new HttpTenantPageReader(app(ContractCatalog::class), $client));
    }

    public function test_routes_both_scope_types_and_maps_false_without_inventing_states(): void
    {
        foreach (['school' => 'school', 'ministry' => 'government'] as $type => $owner) {
            $response = $this->wire(['scope_type' => $type, 'after_id' => null, 'limit' => 1])->assertOk();
            $response->assertJsonPath('data.result', ['tenants' => [['id' => self::ID, 'state' => false]], 'next_after_id' => self::ID]);
            $sent = $this->sent[array_key_last($this->sent)];
            $this->assertSame(['type' => 'platform', 'owner' => $owner, 'id' => null, 'purpose' => 'tenants.read'], $sent['body']['scope']);
            $this->assertSame(['after_id' => null, 'limit' => 1], $sent['body']['payload']);
            $this->assertSame($this->body['correlation_id'], $sent['body']['correlation_id']);
            $this->assertSame($this->body['operation_id'], $sent['body']['causation_id']);
            $this->assertNull($sent['body']['actor_credential']);
            $this->assertSame('Bearer '.str_repeat('o', 32), $sent['request']->getHeaderLine('Authorization'));
        }
    }

    public function test_forwards_cursor_and_accepts_a_real_empty_terminal_page(): void
    {
        $this->mode = 'empty';
        $this->wire(['scope_type' => 'ministry', 'after_id' => self::ID, 'limit' => 1000])->assertOk()
            ->assertJsonPath('data.result', ['tenants' => [], 'next_after_id' => null]);
        $this->assertSame(self::ID, $this->sent[0]['body']['payload']['after_id']);
    }

    public function test_bearer_and_operation_permission_do_not_replace_machine_scope_grants(): void
    {
        $this->wire(bearer: 'unknown-platform-tenants-bearer-00001')->assertUnauthorized();
        $this->wire(bearer: null)->assertUnauthorized();
        config(['platform.wire.credentials.0.operations' => []]);
        $this->wire()->assertForbidden();
        config(['platform.wire.credentials.0.operations' => ['platform.tenants.read'],
            'platform.wire.tenant_directory_machine_grants' => []]);
        $this->wire()->assertForbidden();
        config(['platform.wire.tenant_directory_machine_grants' => ['ai' => ['ministry']]]);
        $this->wire()->assertForbidden();
        $this->assertSame([], $this->sent);
    }

    public function test_denies_owner_round_trips_even_with_an_explicit_grant(): void
    {
        foreach (['school' => 'school', 'ministry' => 'government'] as $type => $caller) {
            config(['platform.wire.credentials.0.caller' => $caller,
                'platform.wire.tenant_directory_machine_grants' => [$caller => [$type]]]);
            $this->wire(['scope_type' => $type, 'after_id' => null, 'limit' => 1])->assertForbidden();
        }
        $this->assertSame([], $this->sent);
    }

    public function test_denies_user_credentials_and_tenant_or_wrong_owner_scopes_before_io(): void
    {
        foreach ([['type' => 'school', 'id' => self::ID], ['owner' => 'school'],
            ['id' => self::ID], ['purpose' => 'settings.snapshot']] as $scope) {
            $this->wire(scope: $scope)->assertForbidden();
        }
        $this->wire(actor: 'opaque-user-credential')->assertForbidden();
        $this->assertSame([], $this->sent);
    }

    public function test_rejects_unbounded_or_invalid_page_inputs_before_io(): void
    {
        foreach ([0, -1, 1001, 1.5] as $limit) {
            $this->wire(['scope_type' => 'school', 'after_id' => null, 'limit' => $limit])->assertUnprocessable();
        }
        $this->wire(['scope_type' => 'person', 'after_id' => null, 'limit' => 1])->assertUnprocessable();
        $this->wire(['scope_type' => 'school', 'after_id' => 'bad-uuid', 'limit' => 1])->assertUnprocessable();
        $this->wire(['scope_type' => 'school', 'limit' => 1])->assertUnprocessable();
        $this->assertSame([], $this->sent);
    }

    public function test_missing_endpoint_and_http_inside_transaction_fail_closed_without_io(): void
    {
        DB::transaction(fn () => $this->wire()->assertStatus(503));
        config(['platform.wire.tenant_owners.school' => []]);
        $this->wire()->assertStatus(503)->assertJsonPath('code', 'unavailable');
        $this->assertSame([], $this->sent);
    }

    public function test_owner_failures_and_invalid_or_nonadvancing_pages_never_become_success(): void
    {
        foreach (['connect', 'timeout', 'forbidden', 'malformed', 'string_state', 'bad_uuid', 'over_limit', 'bad_cursor', 'wrong_operation'] as $mode) {
            $this->mode = $mode;
            $this->wire()->assertStatus(503)->assertJsonPath('code', 'unavailable');
        }
        $this->mode = 'success';
        $this->wire(['scope_type' => 'school', 'after_id' => self::ID, 'limit' => 1])->assertStatus(503);
        $this->assertCount(10, $this->sent); // one attempt each; no retries
    }

    private array $body = [];

    private function wire(?array $payload = null, array $scope = [], ?string $actor = null, ?string $bearer = self::BEARER): TestResponse
    {
        app()->forgetInstance(WireKernel::class);
        app()->forgetInstance(CredentialStore::class);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
        $this->body = [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
            'actor_credential' => $actor, 'reason' => null,
            'scope' => array_replace(['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => 'tenants.read'], $scope),
            'payload' => $payload ?? ['scope_type' => 'school', 'after_id' => null, 'limit' => 1],
        ];
        $client = $bearer === null ? $this->flushHeaders() : $this->withToken($bearer);

        return $client->postJson('/internal/v1/tenants/read', $this->body);
    }

    private function reply(RequestInterface $request): Response
    {
        if ($this->mode === 'connect') {
            throw new ConnectException('offline', $request);
        }
        if ($this->mode === 'timeout') {
            throw new RequestException('timeout', $request);
        }
        if ($this->mode === 'forbidden') {
            return new Response(403);
        }
        if ($this->mode === 'malformed') {
            return new Response(200, [], '{}');
        }
        $body = json_decode((string) $request->getBody(), true);
        $row = ['id' => $this->mode === 'bad_uuid' ? 'invalid' : self::ID,
            'is_active' => $this->mode === 'string_state' ? 'inactive' : false];
        $page = ['tenants' => [$row], 'next_after_id' => self::ID];
        if ($this->mode === 'empty') {
            $page = ['tenants' => [], 'next_after_id' => null];
        } elseif ($this->mode === 'over_limit') {
            $page['tenants'][] = $row;
        } elseif ($this->mode === 'bad_cursor') {
            $page['next_after_id'] = '01920000-0000-7000-8000-000000000005';
        }

        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'operation_id' => $this->mode === 'wrong_operation' ? (string) Str::uuid7() : $body['operation_id'],
            'status' => 'done', 'revision' => null, 'data' => ['result' => $page],
        ], JSON_THROW_ON_ERROR));
    }
}
