<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Lifecycle;

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PDOException;
use Platform\Application\Lifecycle\PolicyDestructiveIntents;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use RuntimeException;

final class PolicyIntentWireTest extends ServiceTestCase
{
    use DatabaseMigrations;

    private const BEARER = 'policy-intent-wire-test-secret-notifications';

    private const OTHER_BEARER = 'policy-intent-wire-test-secret-school-service';

    private string $school;

    private string $operation;

    private string $batch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SetScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
        $this->school = (string) Str::uuid();
        $this->operation = (string) Str::uuid();
        $this->batch = hash('sha256', 'immutable remote batch');
        $operations = ['platform.policy_intents.acquire', 'platform.policy_intents.read'];
        config(['platform.wire.credentials' => [
            ['caller' => 'notifications', 'sha256' => hash('sha256', self::BEARER), 'operations' => $operations, 'testing' => true],
            ['caller' => 'school', 'sha256' => hash('sha256', self::OTHER_BEARER), 'operations' => $operations, 'testing' => true],
        ], 'platform.wire.policy_intent_machine_grants' => [
            'notifications' => $this->grants(), 'school' => $this->grants(),
        ]]);
    }

    protected function tearDown(): void
    {
        // Test schema owner only: production custody forbids deleting records, including during rollback.
        $pdo = DB::connection()->getPdo();
        $pdo->exec('ALTER TABLE retention_policy_intents DISABLE TRIGGER retention_policy_intent_custody');
        $pdo->exec('DELETE FROM retention_policy_intents');
        $pdo->exec('ALTER TABLE retention_policy_intents ENABLE TRIGGER retention_policy_intent_custody');
        $pdo->exec('DELETE FROM platform_wire_commands');
        parent::tearDown();
    }

    public function test_acquire_read_and_retry_preserve_exact_durable_custody(): void
    {
        $first = $this->wire('acquire')->assertOk()->assertJsonPath('data.result', [
            'intent_operation_id' => $this->operation, 'school_id' => $this->school,
            'caller_service' => 'notifications', 'policy_key' => 'ntf.retention_days',
            'batch_hash' => $this->batch, 'retention_days' => 365, 'status' => 'in_flight', 'completion_receipt_hash' => null,
        ])->json('data.result');
        $this->wire('acquire')->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true')
            ->assertJsonPath('data.result', fn (array $record): bool => $record == $first);
        $this->wire('read')->assertOk()->assertJsonPath('data.result', $first);
        // Wire cache expiry cannot erase the durable owner identity or acquire a new policy snapshot.
        DB::table('platform_wire_commands')->delete();
        $this->wire('acquire')->assertOk()->assertJsonPath('data.result', $first);
        $this->assertSame(1, $this->countRecords());
    }

    public function test_lost_acquisition_response_recovers_by_read_and_same_operation(): void
    {
        $loseResponse = true;
        Event::listen(TransactionCommitted::class, function () use (&$loseResponse): void {
            if ($loseResponse) {
                $loseResponse = false;
                throw new RuntimeException('Test-only lost committed response.');
            }
        });
        $this->wire('acquire')->assertStatus(503)->assertJsonPath('outcome', 'unknown');
        $this->wire('read')->assertOk()->assertJsonPath('data.result.status', 'in_flight');
        $this->wire('acquire')->assertOk()->assertJsonPath('data.result.intent_operation_id', $this->operation);
        $this->assertSame(1, $this->countRecords());
    }

    public function test_authentication_and_separate_current_operation_grants_are_required(): void
    {
        foreach (['acquire', 'read'] as $action) {
            $this->wire($action, bearer: null)->assertUnauthorized();
            $this->wire($action, bearer: 'unknown-policy-intent-wire-test-secret')->assertUnauthorized();
        }
        config(['platform.wire.policy_intent_machine_grants.notifications' => []]);
        $this->wire('acquire')->assertForbidden();
        $this->wire('read')->assertForbidden();
        config(['platform.wire.policy_intent_machine_grants.notifications' => $this->grants()]);
        config(['platform.wire.credentials.0.operations' => ['platform.policy_intents.read']]);
        $this->wire('acquire')->assertForbidden();
        config(['platform.wire.credentials.0.operations' => ['platform.policy_intents.acquire']]);
        $this->wire('acquire')->assertOk();
        $this->wire('read')->assertForbidden();
        config(['platform.wire.credentials.0.operations' => ['platform.policy_intents.acquire', 'platform.policy_intents.read'],
            'platform.wire.policy_intent_machine_grants.notifications' => [
                'platform.policy_intents.read' => [$this->school => ['ntf.retention_days']],
            ]]);
        $this->wire('acquire')->assertForbidden(); // A cached success never bypasses a revoked acquire grant.
        $this->wire('read')->assertOk();
        config(['platform.wire.policy_intent_machine_grants.notifications' => [
            'platform.policy_intents.acquire' => [$this->school => ['ntf.retention_days']],
        ]]);
        $this->wire('read')->assertForbidden();
    }

    public function test_malformed_wildcard_and_foreign_grants_cannot_create_or_read_custody(): void
    {
        $acquire = 'platform.policy_intents.acquire';
        foreach ([[], true, ['*' => $this->grants()], ['notifications' => true], ['notifications' => 'all'],
            ['notifications' => [$acquire => true]], ['notifications' => [$acquire => ['*' => ['ntf.retention_days']]]],
            ['notifications' => [$acquire => [$this->school => ['*']]]],
            ['notifications' => [$acquire => [$this->school => ['audit.retention_days']]]],
            ['notifications' => [$acquire => [$this->school => 'ntf.retention_days']]],
            ['notifications' => ['*' => [$this->school => ['ntf.retention_days']]]],
        ] as $grants) {
            config(['platform.wire.policy_intent_machine_grants' => $grants]);
            $this->wire('acquire')->assertForbidden();
            $this->wire('read')->assertForbidden();
        }
        $this->assertSame(0, $this->countRecords());
    }

    public function test_machine_scope_must_name_the_exact_school_owner_and_purpose(): void
    {
        foreach (['acquire', 'read'] as $action) {
            foreach ([['type' => 'platform', 'id' => null], ['owner' => 'school'], ['id' => (string) Str::uuid()],
                ['id' => strtoupper($this->school)], ['id' => 'invalid'], ['purpose' => 'settings.snapshot']] as $scope) {
                $this->wire($action, scope: $scope)->assertForbidden();
            }
            $this->wire($action, actor: 'opaque-actor-credential')->assertForbidden();
        }
        $this->assertSame(0, $this->countRecords());
    }

    public function test_caller_school_policy_operation_and_digest_cannot_be_substituted(): void
    {
        $this->wire('acquire')->assertOk();
        $this->wire('acquire', bearer: self::OTHER_BEARER)->assertStatus(409);
        $this->wire('read', bearer: self::OTHER_BEARER)->assertNotFound()->assertJsonMissingPath('data.result');
        $otherSchool = (string) Str::uuid();
        $grants = $this->grants();
        foreach ($grants as &$schools) {
            $schools[$otherSchool] = ['ntf.retention_days'];
            $schools[$this->school][] = 'audit.retention_days';
        }
        unset($schools);
        config(['platform.wire.policy_intent_machine_grants.notifications' => $grants]);
        $this->wire('acquire', scope: ['id' => $otherSchool])->assertStatus(409);
        $this->wire('read', scope: ['id' => $otherSchool])->assertNotFound();
        $this->wire('read', payload: ['policy_key' => 'audit.retention_days'])->assertNotFound();
        $this->wire('read', payload: ['batch_hash' => hash('sha256', 'tampered')])->assertNotFound();
        $this->wire('read', payload: ['intent_operation_id' => (string) Str::uuid()])->assertNotFound();
        $this->wire('acquire', payload: ['policy_key' => 'audit.retention_days'])->assertStatus(409);
        $this->wire('acquire', payload: ['batch_hash' => hash('sha256', 'tampered')])->assertStatus(409);
        $this->assertSame(1, $this->countRecords());
    }

    public function test_schema_rejects_spoofed_identity_and_caller_asserted_completion(): void
    {
        foreach (['acquire', 'read'] as $action) {
            foreach ([['caller_service' => 'school'], ['school_id' => (string) Str::uuid()],
                ['outcome' => 'completed', 'receipt_hash' => hash('sha256', 'caller assertion')],
                ['batch_hash' => strtoupper($this->batch)], ['batch_hash' => 'invalid'],
                ['policy_key' => 'ntf.enabled'], ['policy_key' => str_repeat('x', 121).'.retention_days']] as $payload) {
                $this->wire($action, payload: $payload)->assertUnprocessable();
            }
        }
        $this->wire('read', payload: ['intent_operation_id' => strtoupper($this->operation)])->assertUnprocessable();
        $this->assertSame(0, $this->countRecords());
    }

    public function test_remote_completion_remains_absent_and_policy_writes_stay_blocked(): void
    {
        $this->wire('acquire')->assertOk();
        $this->wire('complete', payload: [
            'intent_operation_id' => $this->operation, 'outcome' => 'completed', 'receipt_hash' => hash('sha256', 'invented proof'),
        ])->assertNotFound();
        $this->wire('read')->assertOk()->assertJsonPath('data.result.status', 'in_flight')
            ->assertJsonPath('data.result.completion_receipt_hash', null);
        try {
            $this->inSchool(fn () => app(SettingsPort::class)->put('ntf.retention_days', 'school', $this->school, 500));
            self::fail('An unverified completion released the policy.');
        } catch (QueryException $error) {
            self::assertSame('55P03', (string) $error->getCode());
        }
    }

    public function test_caller_custody_is_immutable_and_legacy_records_cannot_be_adopted(): void
    {
        $this->wire('acquire')->assertOk();
        try {
            DB::connection()->getPdo()->prepare('UPDATE retention_policy_intents SET caller_service = ? WHERE operation_id = ?')
                ->execute(['school', $this->operation]);
            self::fail('Caller custody was rewritten.');
        } catch (PDOException $error) {
            self::assertSame('55000', $error->getCode());
        }
        $this->operation = (string) Str::uuid();
        $legacy = $this->inSchool(fn () => app(PolicyDestructiveIntents::class)->acquire($this->operation, 'ntf.retention_days', $this->batch));
        $this->assertNull($legacy['caller_service']);
        $this->wire('read')->assertNotFound();
        $this->wire('acquire')->assertStatus(409);
    }

    public function test_read_returns_current_terminal_state_instead_of_cached_acquire_receipt(): void
    {
        $this->wire('acquire')->assertOk();
        // Existing owner-local completion is a fixture, never exposed as consumer evidence verification.
        $receipt = hash('sha256', 'owner-local fixture receipt');
        $this->inSchool(fn () => app(PolicyDestructiveIntents::class)->complete($this->operation, $this->batch, 'not_executed', $receipt));
        $this->wire('read')->assertOk()->assertJsonPath('data.result.status', 'not_executed')
            ->assertJsonPath('data.result.completion_receipt_hash', $receipt);
        $this->wire('acquire')->assertOk()->assertJsonPath('data.result.status', 'in_flight');
        DB::table('platform_wire_commands')->delete();
        $this->wire('acquire')->assertOk()->assertJsonPath('data.result.status', 'not_executed');
        $this->assertSame(1, $this->countRecords());
    }

    private function grants(): array
    {
        return [
            'platform.policy_intents.acquire' => [$this->school => ['ntf.retention_days']],
            'platform.policy_intents.read' => [$this->school => ['ntf.retention_days']],
        ];
    }

    private function countRecords(): int
    {
        return (int) DB::connection()->getPdo()->query('SELECT count(*) FROM retention_policy_intents')->fetchColumn();
    }

    private function inSchool(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }

    private function wire(string $action, array $payload = [], array $scope = [], ?string $actor = null, ?string $bearer = self::BEARER): TestResponse
    {
        app()->forgetInstance(WireKernel::class);
        app()->forgetInstance(CredentialStore::class);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
        $body = [
            'operation_id' => $action === 'acquire' ? $this->operation : (string) Str::uuid(),
            'correlation_id' => (string) Str::uuid(), 'causation_id' => null, 'actor_credential' => $actor, 'reason' => null,
            'scope' => array_replace(['type' => 'school', 'owner' => 'platform', 'id' => $this->school, 'purpose' => 'policy_intents.'.$action], $scope),
            'payload' => array_replace(['policy_key' => 'ntf.retention_days', 'batch_hash' => $this->batch]
                + ($action === 'read' ? ['intent_operation_id' => $this->operation] : []), $payload),
        ];
        $client = $bearer === null ? $this->flushHeaders() : $this->withToken($bearer);

        return $client->postJson('/internal/v1/policy-intents/'.$action, $body);
    }
}
