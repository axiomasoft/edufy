<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Boundary;

use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\School;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Actual school_runtime and School HTTP app. Autonomous authority is the named Moderation credential, not a principal double. */
final class SchoolCommandRuntimeTest extends ServiceTestCase
{
    use CommittedDatabase;

    private OwnerApplications $owners;

    private string|false $previousRuntimes;

    private array $workerEnvironment;

    private array $schools;

    private string $user;

    private string $otherUser;

    private string $bearer;

    private array $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        self::assertSame('school_runtime', DB::selectOne('SELECT session_user AS login')->login);
        [$this->user, $this->otherUser] = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $this->schools = [School::factory()->create(['is_active' => true])->id, School::factory()->create(['is_active' => false])->id];
        foreach ($this->schools as $school) {
            $this->scope($school, function () use ($school): void {
                foreach ([$this->user, $this->otherUser] as $user) {
                    SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $user, 'position' => 'Teacher']);
                }
            });
        }
        $this->owners = new OwnerApplications;
        $this->previousRuntimes = getenv('EDUFY_TEST_RUNTIME_APPS');
        $runtimes = json_decode($this->previousRuntimes, true, flags: JSON_THROW_ON_ERROR);
        $runtimes['school'] = ['username' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'password' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'database_owner' => getenv('DB_USERNAME')];
        putenv('EDUFY_TEST_RUNTIME_APPS='.json_encode($runtimes, JSON_THROW_ON_ERROR));
        $this->bearer = bin2hex(random_bytes(24));
        $operations = array_map(fn (string $op): string => 'school.platform_ban_staff_membership.'.$op, $this->operations());
        $this->credentials = [
            ['caller' => 'moderation', 'sha256' => hash('sha256', $this->bearer), 'operations' => $operations, 'testing' => true],
            // Even a mistakenly allowlisted foreign caller is not autonomous Moderation authority.
            ['caller' => 'community', 'sha256' => hash('sha256', $this->bearer.'foreign'), 'operations' => $operations, 'testing' => true],
        ];
        $this->workerEnvironment = ['EDUFY_TEST_WIRE_CREDENTIALS' => json_encode($this->credentials, JSON_THROW_ON_ERROR)];
    }

    protected function tearDown(): void
    {
        $this->owners->stop();
        putenv($this->previousRuntimes === false ? 'EDUFY_TEST_RUNTIME_APPS' : 'EDUFY_TEST_RUNTIME_APPS='.$this->previousRuntimes);
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_all_four_commands_survive_post_commit_sigkill_and_fresh_http_replay(): void
    {
        foreach ($this->operations() as $operation) {
            $this->setActive(! str_starts_with($operation, 'restore'));
            $input = $this->input($operation);
            $path = storage_path('committed-'.Str::uuid7().'.json');
            $worker = $this->worker($input + ['kill_after_commit' => true, 'commit_evidence' => $path]);
            try {
                $worker->run();
            } catch (ProcessSignaledException) {
                // Prove the process died before returning an HTTP response.
            }
            self::assertTrue($worker->hasBeenSignaled(), $worker->getErrorOutput().$worker->getOutput());
            self::assertSame(SIGKILL, $worker->getTermSignal());
            self::assertSame('', $worker->getOutput());
            $committed = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('school_runtime', $committed['login']);
            $this->assertMembershipEffect($operation);
            $before = $this->effects();
            $retry = $this->invoke($input);
            self::assertSame(200, $retry['status'], json_encode($retry));
            self::assertSame('true', $retry['replay']);
            self::assertSame($this->canonical($committed['body']), $this->canonical($retry['body']));
            self::assertSame($before, $this->effects());
        }
        self::assertSame(4, DB::table('org_wire_commands')->count());
        self::assertSame(604800, (int) DB::selectOne('SELECT min(extract(epoch FROM retain_until - created_at)) AS seconds FROM org_wire_commands')->seconds);
        self::assertStringNotContainsString($this->bearer, json_encode(DB::table('org_wire_commands')->get()->all()));
        self::assertStringNotContainsString('actor_credential', json_encode(DB::table('org_wire_commands')->get()->all()));
    }

    public function test_two_processes_contend_for_each_of_the_four_exact_operations(): void
    {
        foreach ($this->operations() as $operation) {
            $this->setActive(! str_starts_with($operation, 'restore'));
            $input = $this->input($operation);
            $barrier = storage_path('concurrent-'.Str::uuid7());
            $left = $this->worker($input + ['barrier' => $barrier]);
            $right = $this->worker($input + ['barrier' => $barrier]);
            $left->start();
            $right->start();
            try {
                $deadline = microtime(true) + 10;
                while (count(glob($barrier.'.*')) !== 2) {
                    self::assertTrue($left->isRunning() && $right->isRunning() && microtime(true) < $deadline, $left->getErrorOutput().$right->getErrorOutput());
                    usleep(10_000);
                }
                touch($barrier);
                $left->wait();
                $right->wait();
                self::assertTrue($left->isSuccessful(), $left->getErrorOutput());
                self::assertTrue($right->isSuccessful(), $right->getErrorOutput());
                $a = json_decode($left->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                $b = json_decode($right->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame([200, 200], [$a['status'], $b['status']]);
                self::assertNotSame($a['pid'], $b['pid']);
                self::assertSame($this->canonical($a['body']), $this->canonical($b['body']));
                self::assertSame(1, count(array_filter([$a, $b], fn ($r) => $r['replay'] === 'true')));
                $this->assertMembershipEffect($operation);
            } finally {
                touch($barrier);
                $left->stop();
                $right->stop();
            }
        }
        self::assertSame(4, DB::table('org_wire_commands')->count());
    }

    public function test_exact_body_school_operation_and_authenticated_caller_bind_replay_and_current_revocation_wins(): void
    {
        foreach ($this->operations() as $operation) {
            $input = $this->input($operation);
            self::assertSame(200, $this->invoke($input)['status']);
            $before = $this->effects();
            $changed = $input;
            $changed['envelope']['payload']['user_id'] = $this->otherUser;
            self::assertSame('idempotency_conflict', $this->invoke($changed)['body']['code']);
            $changed = $input;
            $changed['envelope']['scope']['id'] = $this->schools[1];
            self::assertSame(403, $this->invoke($changed)['status']);
            if (str_ends_with($operation, '_for_school')) {
                $changed['envelope']['payload']['school_id'] = $this->schools[1];
                self::assertSame(409, $this->invoke($changed)['status']);
            }
            $changed = $input;
            $changed['path'] = $this->input(str_starts_with($operation, 'restore') ? str_replace('restore', 'deactivate', $operation) : str_replace('deactivate', 'restore', $operation))['path'];
            self::assertSame(409, $this->invoke($changed)['status']);
            $changed = $input;
            $changed['caller'] = 'community';
            $changed['bearer'] .= 'foreign';
            self::assertSame(403, $this->invoke($changed)['status']);
            self::assertSame(401, $this->invoke($input, [])['status']);
            $revoked = $this->credentials;
            $revoked[0]['operations'] = [];
            self::assertSame(403, $this->invoke($input, $revoked)['status']);
            self::assertSame('true', $this->invoke($input)['replay']);
            self::assertSame($before, $this->effects());
        }
        self::assertSame(4, DB::table('org_wire_commands')->count());
    }

    public function test_terminal_partial_errors_and_transient_unknown_roll_back_memberships_before_outcome(): void
    {
        foreach ($this->operations() as $operation) {
            foreach (['terminal_partial', 'transient_partial', 'fail_remember'] as $fault) {
                $this->setActive(! str_starts_with($operation, 'restore'));
                $input = $this->input($operation);
                $before = $this->effects();
                $count = DB::table('org_wire_commands')->count();
                $response = $this->invoke($input + [$fault => true]);
                self::assertSame($fault === 'terminal_partial' ? 409 : 503, $response['status'], json_encode($response));
                self::assertSame($before, $this->effects());
                self::assertSame($count + ($fault === 'terminal_partial' ? 1 : 0), DB::table('org_wire_commands')->count());
                $retry = $this->invoke($input);
                if ($fault === 'terminal_partial') {
                    self::assertSame('true', $retry['replay']);
                    self::assertSame($this->canonical($response['body']), $this->canonical($retry['body']));
                } else {
                    self::assertSame('unknown', $response['body']['outcome']);
                    self::assertSame(200, $retry['status']);
                    $this->assertMembershipEffect($operation);
                }
            }
        }
    }

    public function test_ambient_commands_refuse_before_any_registry_or_membership_sql(): void
    {
        foreach ($this->operations() as $operation) {
            $before = $this->effects();
            $result = $this->invoke($this->input($operation) + ['ambient' => true]);
            self::assertSame(503, $result['status']);
            self::assertSame([], array_values(array_filter($result['queries'], fn ($sql) => str_contains($sql, 'org_wire_commands') || str_contains($sql, 'idt_school_staff'))));
            self::assertSame($before, $this->effects());
        }
        self::assertSame(0, DB::table('org_wire_commands')->count());
    }

    public function test_real_identity_account_read_is_available_without_turning_autonomous_action_into_principal_authority(): void
    {
        $secret = bin2hex(random_bytes(24));
        $url = $this->owners->serve('identity', [['caller' => 'school', 'sha256' => hash('sha256', $secret), 'testing' => true,
            'operations' => ['identity.principal.resolve']]]);
        $client = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'), new OwnerEndpoint('school', 'identity', $url, $secret, true));
        $context = new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principal.resolve']);
        self::assertTrue(($client->call('identity.principal.resolve', ['account_ids' => [$this->user]], $context)->data['result']['accounts'][0]['exists'] ?? null));
        foreach ($this->operations() as $operation) {
            $input = $this->input($operation);
            self::assertNull($input['envelope']['actor_credential']);
            self::assertSame(200, $this->invoke($input)['status']);
            $forged = $this->input($operation);
            $forged['bearer'] = str_repeat('x', 48);
            $forged['envelope']['payload']['authorized'] = true;
            self::assertSame(401, $this->invoke($forged)['status']);
        }
    }

    private function operations(): array
    {
        return ['deactivate_all_for_user', 'deactivate_for_school', 'restore_all_for_user', 'restore_for_school'];
    }

    private function input(string $operation): array
    {
        $school = str_ends_with($operation, '_for_school') ? $this->schools[0] : null;

        return ['path' => '/internal/v1/platform-ban-staff-membership/'.str_replace('_', '-', $operation), 'caller' => 'moderation', 'bearer' => $this->bearer,
            'envelope' => ['operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
                'actor_credential' => null, 'reason' => null, 'expected_revision' => null,
                'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => 'school', 'id' => $school, 'purpose' => 'platform_ban_staff_membership.'.$operation],
                'payload' => ['user_id' => $this->user] + ($school === null ? [] : ['school_id' => $school])]];
    }

    private function worker(array $input, ?array $credentials = null): Process
    {
        $runtime = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR)['school'];
        $env = array_replace(getenv(), $this->workerEnvironment, ['EDUFY_TEST_PROVIDERS' => '', 'EDUFY_TEST_APP' => base_path(),
            'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'], 'DB_SCHEMA' => 'school',
            'EDUFY_TEST_DB_OWNER' => $runtime['database_owner'], 'EDUFY_TEST_DATABASE' => 'guarded']);
        if ($credentials !== null) {
            $env['EDUFY_TEST_WIRE_CREDENTIALS'] = json_encode($credentials, JSON_THROW_ON_ERROR);
        }
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/Fixtures/command-durability.php', json_encode($input, JSON_THROW_ON_ERROR)], dirname(base_path(), 2), $env);
        $process->setTimeout(30);

        return $process;
    }

    private function invoke(array $input, ?array $credentials = null): array
    {
        $worker = $this->worker($input, $credentials);
        $worker->mustRun();
        $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('school_runtime', $result['login']);
        self::assertSame(0, $result['transaction_level']);
        $evidenceDirectory = dirname(base_path(), 2).'/storage/hybrid/school-durable-command-runtime';
        if (! is_dir($evidenceDirectory) && ! @mkdir($evidenceDirectory, 0775, true) && ! is_dir($evidenceDirectory)) {
            self::fail('Cannot create command runtime evidence directory: '.$evidenceDirectory);
        }
        file_put_contents($evidenceDirectory.'/runtime-'.getenv('TEST_RUN_ID').'.jsonl',
            json_encode(['path' => $input['path'], 'result' => $result], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);

        return $result;
    }

    private function scope(string $school, callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school), $operation);
    }

    private function setActive(bool $active): void
    {
        foreach ($this->schools as $school) {
            $this->scope($school, fn () => SchoolStaff::query()->where('user_id', $this->user)->update(['is_active' => $active, 'fired_at' => $active ? null : '2026-01-01']));
        }
    }

    private function assertMembershipEffect(string $operation): void
    {
        foreach ($this->schools as $index => $school) {
            $staff = $this->scope($school, fn () => SchoolStaff::query()->where('user_id', $this->user)->firstOrFail());
            // Preserve the existing platform-scoped restoreAll writer: its tenant predicate selects no school rows.
            $active = match ($operation) {
                'deactivate_all_for_user', 'restore_all_for_user' => false,
                'deactivate_for_school' => $index !== 0,
                'restore_for_school' => $index === 0,
            };
            self::assertSame($active, $staff->is_active);
            self::assertSame($active, $staff->fired_at === null);
            self::assertSame('Teacher', $staff->position);
            self::assertTrue($this->scope($school, fn () => SchoolStaff::query()->where('user_id', $this->otherUser)->firstOrFail()->is_active));
        }
    }

    private function effects(): array
    {
        $memberships = [];
        foreach ($this->schools as $school) {
            $memberships[$school] = $this->scope($school, fn () => SchoolStaff::query()->orderBy('id')->get()->toArray());
        }

        return [$memberships, DB::table('carrier_outbox')->orderBy('id')->get()->toArray(), DB::table('azg_audit_log')->orderBy('id')->get()->toArray()];
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->canonical(...), $value);
    }
}
