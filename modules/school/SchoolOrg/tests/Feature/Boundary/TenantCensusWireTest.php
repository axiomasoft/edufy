<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Boundary;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use SchoolOrg\Domain\Models\School;

final class TenantCensusWireTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string BEARER = 'school-census-owner-test-secret-00000001';

    private const array IDS = [
        '01920000-0000-7000-8000-000000000002',
        '01920000-0000-7000-8000-000000000004',
        '01920000-0000-7000-8000-000000000006',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        config(['school.wire.credentials' => [[
            'caller' => 'platform', 'sha256' => hash('sha256', self::BEARER),
            'operations' => ['school.tenants.census', 'school.tenants.read'], 'testing' => true,
        ]], 'school.wire.tenant_census_machine_grants' => ['platform' => ['school']]]);
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_bounded_pages_certify_all_owner_facts_and_retry_the_same_prefix(): void
    {
        foreach ([2, 0, 1] as $i) {
            School::factory()->create(['id' => self::IDS[$i], 'is_active' => $i !== 1]);
        }
        $operation = (string) Str::uuid7();
        $first = $this->wire(operation: $operation)->assertOk()->json('data.result');
        self::assertSame($first, $this->wire(operation: $operation)->assertOk()->json('data.result'));
        self::assertFalse($first['complete']);
        self::assertSame(2, $first['count']);
        self::assertSame($operation, $first['census_id']);
        self::assertSame($first['proof'], $first['next_cursor']);
        self::assertSame([
            ['id' => self::IDS[0], 'is_active' => true], ['id' => self::IDS[1], 'is_active' => false],
        ], $first['tenants']);
        $last = $this->wire($first['next_cursor'])->assertOk()->json('data.result');
        self::assertSame($last, $this->wire($first['next_cursor'])->assertOk()->json('data.result'));
        self::assertTrue($last['complete']);
        self::assertNull($last['next_cursor']);
        self::assertSame([['id' => self::IDS[2], 'is_active' => true]], $last['tenants']);
        self::assertSame(3, $last['count']);
        self::assertSame($first['generation'], $last['generation']);
        self::assertSame($first['census_id'], $last['census_id']);
        $digest = hash('sha256', 'school.tenants.census:v1');
        foreach ([...$first['tenants'], ...$last['tenants']] as $row) {
            $digest = hash('sha256', $digest.':'.$row['id'].':'.($row['is_active'] ? '1' : '0'));
        }
        self::assertSame($digest, $last['digest']);
        self::assertNotSame($digest, $first['digest']); // Dropping the last page is detectable.
        $validated = $this->wire($last['proof'])->assertOk()->json('data.result');
        self::assertSame(array_replace($last, ['tenants' => []]), $validated);
    }

    public function test_any_committed_school_mutation_invalidates_partial_and_complete_proofs(): void
    {
        foreach (self::IDS as $id) {
            School::factory()->create(['id' => $id]);
        }
        $mutations = [
            fn () => School::factory()->create(['id' => '01920000-0000-7000-8000-000000000001']),
            fn () => School::factory()->create(['id' => '01920000-0000-7000-8000-000000000009']),
            fn () => DB::table('org_schools')->where('id', self::IDS[0])->delete(),
            fn () => DB::table('org_schools')->where('id', self::IDS[2])->delete(),
            fn () => DB::table('org_schools')->where('id', self::IDS[1])->update(['is_active' => false]),
            fn () => DB::table('org_schools')->where('id', self::IDS[1])->update(['id' => (string) Str::uuid7()]),
            fn () => DB::connection('fixture_admin')->statement('TRUNCATE org_schools CASCADE'),
        ];
        foreach ($mutations as $mutate) {
            $prefix = $this->wire(limit: 1)->assertOk()->json('data.result');
            $complete = $this->wire(limit: 1000)->assertOk()->json('data.result');
            self::assertFalse($prefix['complete']);
            self::assertTrue($complete['complete']);
            $mutate();
            foreach ([[$prefix['proof'], 1], [$complete['proof'], 1000]] as [$proof, $limit]) {
                $this->wire($proof, $limit)->assertStatus(409)
                    ->assertJsonPath('details.0.reason', 'school.census_stale_restart');
            }
        }
        $this->wire()->assertOk()->assertJsonPath('data.result.count', 0)->assertJsonPath('data.result.complete', true);
    }

    public function test_uncommitted_mutation_is_unavailable_and_rollback_preserves_retry(): void
    {
        foreach (self::IDS as $id) {
            School::factory()->create(['id' => $id]);
        }
        $prefix = $this->wire()->assertOk()->json('data.result');
        $expected = $this->wire($prefix['proof'])->assertOk()->json('data.result');
        $writer = DB::connection('fixture_admin');
        $writer->beginTransaction();
        try {
            $writer->table('org_schools')->where('id', self::IDS[0])->delete();
            $this->wire($prefix['proof'])->assertStatus(503)->assertJsonPath('code', 'unavailable');
            $this->wire()->assertStatus(503);
        } finally {
            $writer->rollBack();
        }
        self::assertSame($expected, $this->wire($prefix['proof'])->assertOk()->json('data.result'));
        $writer->beginTransaction();
        try {
            $writer->table('org_schools')->where('id', self::IDS[0])->delete();
            $this->wire($prefix['proof'])->assertStatus(503);
            $writer->commit();
        } finally {
            if ($writer->transactionLevel() > 0) {
                $writer->rollBack();
            }
        }
        $this->wire($prefix['proof'])->assertStatus(409);
    }

    public function test_page_lock_excludes_a_writer_until_the_census_transaction_finishes(): void
    {
        School::factory()->create(['id' => self::IDS[0]]);
        $writer = DB::connection('fixture_admin');
        $writer->statement("SET lock_timeout = '100ms'");
        $attempted = false;
        DB::listen(function ($query) use ($writer, &$attempted): void {
            if ($attempted || ! str_starts_with($query->sql, 'select "id", "is_active" from "org_schools"')) {
                return;
            }
            $attempted = true;
            try {
                $writer->table('org_schools')->where('id', self::IDS[0])->update(['is_active' => false]);
                self::fail('A writer changed owner facts while the page was being certified.');
            } catch (QueryException $e) {
                self::assertSame('55P03', $e->getCode());
            }
        });
        $page = $this->wire()->assertOk()->json('data.result');
        self::assertTrue($attempted);
        self::assertSame([['id' => self::IDS[0], 'is_active' => true]], $page['tenants']);
        $writer->table('org_schools')->where('id', self::IDS[0])->update(['is_active' => false]);
        $this->wire($page['proof'])->assertStatus(409);
    }

    public function test_empty_and_exact_limit_are_complete_but_unavailable_is_never_empty_success(): void
    {
        $empty = $this->wire()->assertOk()->json('data.result');
        self::assertTrue($empty['complete']);
        self::assertSame([], $empty['tenants']);
        self::assertSame(0, $empty['count']);
        self::assertNull($empty['next_cursor']);
        self::assertSame(hash('sha256', 'school.tenants.census:v1'), $empty['digest']);
        School::factory()->create(['id' => self::IDS[0]]);
        $complete = $this->wire(limit: 1)->assertOk()->assertJsonPath('data.result.complete', true)
            ->assertJsonPath('data.result.next_cursor', null)->json('data.result');
        $admin = DB::connection('fixture_admin');
        foreach (['org_schools', 'org_school_census_generation'] as $table) {
            $admin->statement('ALTER TABLE '.$table.' RENAME TO census_unavailable');
            try {
                $this->wire()->assertStatus(503)->assertJsonPath('code', 'unavailable');
                $this->wire($complete['proof'], 1)->assertStatus(503)->assertJsonPath('code', 'unavailable');
            } finally {
                $admin->statement('ALTER TABLE census_unavailable RENAME TO '.$table);
            }
        }
        config(['app.key' => '']);
        $this->wire()->assertStatus(503)->assertJsonPath('details.0.reason', 'school.census_signing_unavailable');
    }

    public function test_rejects_forged_skipped_unbounded_or_rebound_cursors(): void
    {
        foreach (self::IDS as $id) {
            School::factory()->create(['id' => $id]);
        }
        $prefix = $this->wire()->assertOk()->json('data.result');
        [$body, $mac] = explode('.', $prefix['proof']);
        $state = json_decode(base64_decode(strtr($body, '-_', '+/')), true);
        $state['after_id'] = self::IDS[2];
        $state['complete'] = true;
        $forged = rtrim(strtr(base64_encode(json_encode($state)), '+/', '-_'), '=').'.'.$mac;
        foreach ([$forged, 'bad-token', str_repeat('x', 2049)] as $token) {
            $this->wire($token)->assertUnprocessable();
        }
        foreach ([0, -1, 1001, 1.5] as $limit) {
            $this->wire(limit: $limit)->assertUnprocessable();
        }
        $this->wire($prefix['proof'], 1)->assertUnprocessable()->assertJsonPath('details.0.reason', 'school.census_cursor_binding');
        $this->wire(extra: ['after_id' => self::IDS[2]])->assertUnprocessable();
    }

    public function test_machine_authority_is_separate_and_tenant_context_is_restored_on_success_and_failure(): void
    {
        $tenant = app(TenantContext::class);
        $key = new TenantKey('school', (string) Str::uuid7());
        $tenant->runFor($key, function () use ($tenant, $key): void {
            $proof = $this->wire()->assertOk()->json('data.result.proof');
            $tenant->assertKey($key);
            School::factory()->create();
            $this->wire($proof)->assertStatus(409);
            $tenant->assertKey($key);
            $writer = DB::connection('fixture_admin');
            $writer->beginTransaction();
            try {
                $writer->table('org_schools')->update(['is_active' => false]);
                $this->wire()->assertStatus(503);
                $tenant->assertKey($key);
            } finally {
                $writer->rollBack();
            }
        });
        self::assertSame('school_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->wire(actor: 'user-credential')->assertForbidden();
        foreach ([['type' => 'school', 'id' => self::IDS[0]], ['owner' => 'identity'], ['id' => self::IDS[0]], ['purpose' => 'tenants.read']] as $scope) {
            $this->wire(scope: $scope)->assertForbidden();
        }
        $this->wire(bearer: 'unknown-bearer')->assertUnauthorized();
        config(['school.wire.credentials.0.operations' => ['school.tenants.read']]);
        $this->wire()->assertForbidden();
        config(['school.wire.credentials.0.operations' => ['school.tenants.census'],
            'school.wire.tenant_census_machine_grants' => [], 'school.wire.tenant_directory_machine_grants' => ['platform' => ['school']]]);
        $this->wire()->assertForbidden();
        config(['school.wire.tenant_census_machine_grants' => ['platform' => ['school']],
            'school.wire.credentials.0.caller' => 'ai', 'school.wire.tenant_census_machine_grants.ai' => ['school']]);
        $this->wire()->assertForbidden();
    }

    public function test_outer_snapshots_and_direct_generation_rewrites_are_refused(): void
    {
        DB::transaction(function (): void {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->wire()->assertStatus(503)->assertJsonPath('details.0.reason', 'school.census_outer_transaction');
        });
        foreach ([
            fn () => DB::table('org_school_census_generation')->update(['generation' => (string) Str::uuid7()]),
            fn () => DB::table('org_school_census_generation')->delete(),
            fn () => DB::table('org_school_census_generation')->insert(['singleton' => true, 'generation' => (string) Str::uuid7()]),
            fn () => DB::connection('fixture_admin')->statement('TRUNCATE org_school_census_generation'),
        ] as $rewrite) {
            try {
                $rewrite();
                self::fail('The generation must be owned by school mutation triggers.');
            } catch (QueryException $e) {
                self::assertSame('P0001', $e->getCode());
            }
        }
    }

    public function test_legacy_inventory_is_unchanged_with_census_authority_disabled(): void
    {
        School::factory()->create(['id' => self::IDS[0], 'is_active' => false]);
        config(['school.wire.tenant_census_machine_grants' => [],
            'school.wire.tenant_directory_machine_grants' => ['platform' => ['school']]]);
        $this->wire()->assertForbidden();
        $this->withToken(self::BEARER)->postJson('/internal/v1/tenants/read', [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
            'actor_credential' => null, 'reason' => null,
            'scope' => ['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'tenants.read'],
            'payload' => ['after_id' => null, 'limit' => 1],
        ])->assertOk()->assertJsonPath('data.result', [
            'tenants' => [['id' => self::IDS[0], 'is_active' => false]], 'next_after_id' => null,
        ]);
    }

    public function test_migration_roundtrip_rotates_generation_without_changing_owner_rows(): void
    {
        School::factory()->create(['id' => self::IDS[0], 'is_active' => false]);
        $old = $this->wire()->assertOk()->json('data.result');
        OwnerRuntimeFixture::restore();
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_28_030000_create_org_school_census_generation.php';
        $migration->down();
        $migration->up();
        OwnerRuntimeFixture::connect();
        $new = $this->wire()->assertOk()->json('data.result');
        self::assertSame($old['tenants'], $new['tenants']);
        self::assertSame($old['digest'], $new['digest']);
        self::assertNotSame($old['generation'], $new['generation']);
        $this->wire($old['proof'])->assertStatus(409);
    }

    private function wire(?string $cursor = null, int|float $limit = 2, ?string $operation = null, array $scope = [],
        ?string $actor = null, string $bearer = self::BEARER, array $extra = []): TestResponse
    {
        $this->app->forgetInstance(WireKernel::class);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }

        return $this->withToken($bearer)->postJson('/internal/v1/tenants/census', [
            'operation_id' => $operation ?? (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
            'actor_credential' => $actor, 'reason' => null,
            'scope' => array_replace(['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'tenants.census'], $scope),
            'payload' => array_replace(['cursor' => $cursor, 'limit' => $limit], $extra),
        ]);
    }
}
