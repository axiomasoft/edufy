<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Boundary;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\WireKernel;
use Government\Domain\Models\Ministry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

final class TenantDirectoryWireTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const BEARER = 'tenant-directory-owner-test-secret-000001';

    private const IDS = [
        '01920000-0000-7000-8000-000000000001',
        '01920000-0000-7000-8000-000000000003',
        '01920000-0000-7000-8000-000000000005',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        config(['government.wire.credentials' => [[
            'caller' => 'platform', 'sha256' => hash('sha256', self::BEARER),
            'operations' => ['government.tenants.read'], 'testing' => true,
        ]], 'government.wire.tenant_directory_machine_grants' => ['platform' => ['ministry']]]);
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_pages_uuid_order_and_preserves_inactive_owner_facts_and_tenant_context(): void
    {
        foreach ([2, 0, 1] as $i) {
            Ministry::factory()->create(['id' => self::IDS[$i], 'is_active' => $i !== 1]);
        }
        $key = new TenantKey('school', (string) Str::uuid7());
        app(TenantContext::class)->runFor($key, function () use ($key): void {
            $first = $this->wire(['after_id' => null, 'limit' => 2])->assertOk();
            $this->assertSame([
                ['id' => self::IDS[0], 'is_active' => true], ['id' => self::IDS[1], 'is_active' => false],
            ], $first->json('data.result.tenants'));
            $this->assertSame(self::IDS[1], $first->json('data.result.next_after_id'));
            $this->wire(['after_id' => self::IDS[1], 'limit' => 2])->assertOk()
                ->assertExactJson($this->successPage([['id' => self::IDS[2], 'is_active' => true]], null));
            app(TenantContext::class)->assertKey($key);
        });
        $this->assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
    }

    public function test_exact_limit_and_empty_pages_have_no_next_cursor(): void
    {
        $this->wire()->assertOk()->assertJsonPath('data.result', ['tenants' => [], 'next_after_id' => null]);
        Ministry::factory()->create(['id' => self::IDS[1], 'is_active' => false]);
        $this->wire(['after_id' => self::IDS[0], 'limit' => 1])->assertOk()
            ->assertJsonPath('data.result', ['tenants' => [['id' => self::IDS[1], 'is_active' => false]], 'next_after_id' => null]);
        $this->wire(['after_id' => self::IDS[1], 'limit' => 1])->assertOk()->assertJsonPath('data.result.tenants', []);
    }

    public function test_requires_both_transport_permission_and_explicit_platform_machine_authority(): void
    {
        $this->wire(bearer: 'unknown-service-bearer-secret-0000000001')->assertUnauthorized();
        config(['government.wire.credentials.0.operations' => []]);
        $this->wire()->assertForbidden();
        config(['government.wire.credentials.0.operations' => ['government.tenants.read'],
            'government.wire.tenant_directory_machine_grants' => []]);
        $this->wire()->assertForbidden();
        config(['government.wire.tenant_directory_machine_grants' => ['platform' => ['ministry']],
            'government.wire.credentials.0.caller' => 'ai', 'government.wire.tenant_directory_machine_grants.ai' => ['ministry']]);
        $this->wire()->assertForbidden();
    }

    public function test_rejects_user_credentials_and_wrong_scope_owner_id_or_purpose(): void
    {
        foreach ([['type' => 'school', 'id' => self::IDS[0]], ['owner' => 'identity'],
            ['id' => self::IDS[0]], ['purpose' => 'settings.snapshot']] as $change) {
            $this->wire(scope: $change)->assertForbidden();
        }
        $this->wire(actor: 'opaque-user-credential')->assertForbidden();
    }

    public function test_rejects_invalid_or_unbounded_cursors_before_querying(): void
    {
        foreach ([0, -1, 1001, 1.5] as $limit) {
            $this->wire(['after_id' => null, 'limit' => $limit])->assertUnprocessable();
        }
        $this->wire(['after_id' => 'bad-uuid', 'limit' => 1])->assertUnprocessable();
        $this->wire(['limit' => 1])->assertUnprocessable();
        $this->wire(['after_id' => null, 'limit' => 1, 'extra' => true])->assertUnprocessable();
    }

    public function test_unavailable_owner_table_never_becomes_an_empty_success(): void
    {
        $admin = DB::connection('fixture_admin');
        $admin->statement('ALTER TABLE org_ministries RENAME TO tenant_directory_unavailable');
        try {
            $this->wire()->assertStatus(503)->assertJsonPath('code', 'unavailable');
        } finally {
            $admin->statement('ALTER TABLE tenant_directory_unavailable RENAME TO org_ministries');
        }
    }

    private array $lastBody = [];

    private function wire(?array $payload = null, array $scope = [], ?string $actor = null, string $bearer = self::BEARER): TestResponse
    {
        $this->app->forgetInstance(WireKernel::class);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
        $this->lastBody = [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
            'actor_credential' => $actor, 'reason' => null,
            'scope' => array_replace(['type' => 'platform', 'owner' => 'government', 'id' => null, 'purpose' => 'tenants.read'], $scope),
            'payload' => $payload ?? ['after_id' => null, 'limit' => 2],
        ];

        return $this->withToken($bearer)->postJson('/internal/v1/tenants/read', $this->lastBody);
    }

    private function successPage(array $rows, ?string $next): array
    {
        return ['operation_id' => $this->lastBody['operation_id'], 'status' => 'done', 'revision' => null,
            'data' => ['result' => ['tenants' => $rows, 'next_after_id' => $next]]];
    }
}
