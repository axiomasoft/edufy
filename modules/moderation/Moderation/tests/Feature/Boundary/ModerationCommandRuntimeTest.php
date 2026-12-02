<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\Boundary;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Application\Ports\Platform\AuditReadFeed;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\PrescreenVerdict;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\ReportPreparation;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Actual moderation_runtime/app and Identity HTTP; moderator/Commerce/AI facts are named fixtures, not provider availability. */
final class ModerationCommandRuntimeTest extends ServiceTestCase
{
    use CommittedDatabase;

    private OwnerApplications $owners;

    private array $savedEnvironment = [];

    private array $workerEnvironment;

    private string $school;

    private string $actor;

    private string $account;

    private string $bearer;

    protected function setUp(): void
    {
        parent::setUp();
        OwnerRuntimeFixture::connect();
        self::assertSame('moderation_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->school = (string) Str::uuid7();
        $this->account = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->scope(fn () => app(PolicySnapshot::class)->remember('school', $this->school, 1,
            ['mod.held_queue_sla_hours' => 24, 'mod.pending_snapshot_ttl_hours' => 72], [], 3600));
        $this->owners = new OwnerApplications;
        $runtimes = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR);
        $runtimes['moderation'] = ['username' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'password' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'database_owner' => getenv('DB_USERNAME')];
        $this->savedEnvironment['EDUFY_TEST_RUNTIME_APPS'] = getenv('EDUFY_TEST_RUNTIME_APPS');
        putenv('EDUFY_TEST_RUNTIME_APPS='.json_encode($runtimes, JSON_THROW_ON_ERROR));
        $secret = bin2hex(random_bytes(24));
        $identity = $this->owners->serve('identity', [['caller' => 'moderation', 'sha256' => hash('sha256', $secret),
            'testing' => true, 'operations' => ['identity.principals.validate']]]);
        $this->actor = $this->issueActor($this->account);
        $this->bearer = bin2hex(random_bytes(24));
        $operations = array_column(json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/moderation/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR)['operations'], 'id');
        $this->workerEnvironment = ['MODERATION_IDENTITY_URL' => $identity, 'MODERATION_IDENTITY_CREDENTIAL' => $secret,
            'EDUFY_TEST_WIRE_CREDENTIALS' => json_encode([
                ['caller' => 'community', 'sha256' => hash('sha256', $this->bearer), 'operations' => $operations, 'testing' => true],
                ['caller' => 'content', 'sha256' => hash('sha256', $this->bearer.'content'), 'operations' => $operations, 'testing' => true],
            ], JSON_THROW_ON_ERROR)];
    }

    protected function tearDown(): void
    {
        $this->owners->stop();
        foreach ($this->savedEnvironment as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_all_five_commands_survive_commit_response_loss_and_replay_in_fresh_processes(): void
    {
        $prescreen = $this->prescreen();
        $allowed = $this->invoke($prescreen + ['provider' => 'allow', 'effects' => storage_path('allowed.effects')]);
        $cases = [
            $this->input('held-message-reports/open', ['school_id' => $this->school, 'sender_id' => $this->account, 'held_message_key' => (string) Str::uuid7()]),
            $this->input('held-prescreen-queue/enqueue', ['request' => ['school_id' => $this->school, 'surface' => 'school_community',
                'content_ref' => 'held-1', 'body' => 'body', 'request_id' => (string) Str::uuid7(), 'minor_surface' => true]]),
            $this->prescreen('held-object'),
            $this->report(),
            $this->input('verdicts/revoke', ['prescreen_id' => $allowed['body']['data']['result']['prescreen_id'], 'reason' => 'withdraw']),
        ];
        foreach ($cases as $input) {
            $path = storage_path('committed-'.Str::uuid7().'.json');
            $this->killed($input + ['kill_after_commit' => true, 'commit_evidence' => $path]);
            $committed = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('moderation_runtime', $committed['login']);
            $before = $this->effects();
            $retry = $this->invoke($input);
            self::assertSame(200, $retry['status'], json_encode($retry));
            self::assertSame($this->canonical($committed['body']), $this->canonical($retry['body']));
            self::assertSame('true', $retry['headers']['Edufy-Idempotent-Replay']);
            self::assertSame($before, $this->effects());
        }
        self::assertSame(6, DB::table('mod_wire_commands')->count());
        self::assertSame(604800, (int) DB::selectOne('SELECT min(extract(epoch FROM retain_until - created_at)) AS seconds FROM mod_wire_commands')->seconds);
        $stored = json_encode([DB::table('mod_wire_commands')->get()->all(), DB::table('mod_wire_admissions')->get()->all()]);
        self::assertStringNotContainsString($this->actor, $stored);
        self::assertStringNotContainsString('actor_credential', $stored);
    }

    public function test_concurrent_commands_share_one_outcome_and_body_caller_and_actor_are_bound(): void
    {
        $input = $this->report();
        $barrier = storage_path('concurrent-'.Str::uuid7());
        $a = $this->worker($input + ['barrier' => $barrier]);
        $b = $this->worker($input + ['barrier' => $barrier]);
        $a->start();
        $b->start();
        try {
            $this->await(fn () => count(glob($barrier.'.*')) === 2, $a);
            touch($barrier);
            $a->wait();
            self::assertTrue($a->isSuccessful(), $a->getErrorOutput());
            $b->wait();
            self::assertTrue($b->isSuccessful(), $b->getErrorOutput());
            $left = json_decode($a->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $right = json_decode($b->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertNotSame($left['pid'], $right['pid']);
            self::assertContains(200, [$left['status'], $right['status']], json_encode([$left, $right]));
            $committedEffects = $this->effects();
            $completed = [];
            foreach ([$left, $right] as $response) {
                if ($response['status'] === 409) {
                    self::assertSame(['conflict', 'command_in_progress', 'unknown', true, '1'], [
                        $response['body']['code'], $response['body']['details'][0]['reason'], $response['body']['outcome'],
                        $response['body']['retryable'], $response['headers']['Retry-After'],
                    ]);
                    $response = $this->invoke($input);
                }
                self::assertSame(200, $response['status'], json_encode($response));
                $completed[] = $response;
            }
            self::assertSame($this->canonical($completed[0]['body']), $this->canonical($completed[1]['body']));
            self::assertSame(1, count(array_filter($completed, fn (array $response): bool => isset($response['headers']['Edufy-Idempotent-Replay']))));
            self::assertSame(1, $this->scope(fn (): int => Report::query()->count()));
            self::assertSame(1, DB::table('mod_wire_commands')->count());
            self::assertSame($committedEffects, $this->effects());
        } finally {
            touch($barrier);
            $a->stop();
            $b->stop();
        }
        $changed = $input;
        $changed['envelope']['payload']['comment'] = 'changed body';
        self::assertSame('idempotency_conflict', $this->invoke($changed)['body']['code']);
        $other = $input;
        $other['caller'] = 'content';
        $other['bearer'] .= 'content';
        self::assertSame(200, $this->invoke($other)['status']);
        self::assertSame(2, DB::table('mod_wire_commands')->count());
        $wrong = $input;
        $wrong['envelope']['actor_credential'] = $this->issueActor(json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true)[1]);
        self::assertSame(403, $this->invoke($wrong)['status']);
        $wrong['envelope']['actor_credential'] = 'forged';
        self::assertSame(401, $this->invoke($wrong)['status']);
        $tenant = $input;
        $tenant['envelope']['scope']['id'] = (string) Str::uuid7();
        self::assertSame(409, $this->invoke($tenant)['status']);
        $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/crisis-inbox.php', ['action' => 'revoke', 'parent' => $this->account, 'blocked' => true]);
        try {
            self::assertSame(401, $this->invoke($input)['status']);
        } finally {
            $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/crisis-inbox.php', ['action' => 'revoke', 'parent' => $this->account, 'blocked' => false]);
        }
    }

    public function test_prescreen_dispatch_window_rejects_competing_operation_metadata_and_body_without_remote_duplication(): void
    {
        $input = $this->prescreen();
        $barrier = storage_path('dispatch-'.Str::uuid7());
        $effects = storage_path('dispatch.effects');
        $first = $this->worker($input + ['provider' => 'allow', 'effects' => $effects, 'external_barrier' => $barrier]);
        $first->start();
        try {
            $this->await(fn () => is_file($barrier.'.ready'), $first);
            $this->scope(function () use ($input): void {
                DB::transaction(function () use ($input): void {
                    DB::statement("SET LOCAL lock_timeout = '500ms'");
                    PrescreenVerdict::query()->lock('FOR UPDATE NOWAIT')->firstOrFail();
                    DB::table('mod_wire_admissions')->lock('FOR UPDATE NOWAIT')->first();
                    DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 6051))', [hash('sha256', "moderation\0community\0".$input['envelope']['operation_id'])]);
                });
            });
            foreach (['object_id' => 'other-object', 'object_revision' => 2, 'surface' => 'club', 'minor_surface' => false] as $field => $value) {
                $changed = $input;
                $changed['envelope']['payload'][$field] = $value;
                self::assertSame(409, $this->invoke($changed + ['provider' => 'allow', 'effects' => $effects])['status']);
            }
            $body = $input;
            $body['envelope']['payload']['snapshot']['body'] = 'changed';
            $body['envelope']['payload']['content_hash'] = hash('sha256', 'changed');
            self::assertSame(409, $this->invoke($body + ['provider' => 'allow', 'effects' => $effects])['status']);
            self::assertSame(503, $this->invoke($input + ['provider' => 'allow', 'effects' => $effects])['status']);
            self::assertSame(0, DB::table('mod_wire_commands')->count(), 'conflicting attempts cannot poison the admitted operation');
            touch($barrier.'.release');
            $first->wait();
            self::assertTrue($first->isSuccessful(), $first->getErrorOutput());
            self::assertSame(200, json_decode($first->getOutput(), true)['status']);
            self::assertSame(200, $this->invoke($input + ['provider' => 'allow', 'effects' => $effects])['status']);
            self::assertSame("dispatch\n", file_get_contents($effects));
        } finally {
            touch($barrier.'.release');
            $first->stop();
        }
    }

    public function test_unknown_external_loss_keeps_custody_and_prepared_result_retries_only_local_commit(): void
    {
        $input = $this->prescreen();
        $effects = storage_path('unknown.effects');
        $this->killed($input + ['provider' => 'allow', 'effects' => $effects, 'lose_external' => true]);
        self::assertSame(503, $this->invoke($input + ['provider' => 'allow', 'effects' => $effects])['status']);
        self::assertSame("dispatch\n", file_get_contents($effects));
        self::assertSame('started', $this->scope(fn () => PrescreenVerdict::query()->firstOrFail()->preparation));
        self::assertSame(0, DB::table('mod_wire_commands')->count());
        $prepared = $this->prescreen('prepared');
        $before = $this->effects();
        $failed = $this->invoke($prepared + ['provider' => 'hold', 'effects' => $effects, 'fail_remember' => true]);
        self::assertSame([503, 'unknown'], [$failed['status'], $failed['body']['outcome']]);
        self::assertSame($before, $this->effects());
        self::assertSame('prepared', $this->scope(fn () => PrescreenVerdict::query()->where('object_id', 'prepared')->firstOrFail()->preparation));
        $first = $this->invoke($prepared + ['provider' => 'hold', 'effects' => $effects]);
        self::assertSame(200, $first['status']);
        self::assertSame("dispatch\ndispatch\n", file_get_contents($effects));
        self::assertSame(1, $this->scope(fn () => HeldContent::query()->count()));
        self::assertSame(1, DB::table('carrier_outbox')->where('name', 'moderation.provider.unconfigured')->count());
    }

    public function test_terminal_partial_rejection_and_transient_unknown_roll_back_before_retaining_outcomes(): void
    {
        $input = $this->report();
        $before = $this->effects();
        $rejected = $this->invoke($input + ['terminal_partial' => true]);
        self::assertSame([409, 'conflict'], [$rejected['status'], $rejected['body']['code']]);
        self::assertSame($before, $this->effects());
        self::assertSame(1, DB::table('mod_wire_commands')->count());
        $replay = $this->invoke($input);
        self::assertSame('true', $replay['headers']['Edufy-Idempotent-Replay']);
        self::assertSame($this->canonical($rejected['body']), $this->canonical($replay['body']));
        $input = $this->report();
        self::assertSame(503, $this->invoke($input + ['fail_remember' => true])['status']);
        self::assertSame($before, $this->effects());
        self::assertSame(200, $this->invoke($input)['status']);
    }

    public function test_danger_report_optional_ai_runs_outside_locks_and_prepared_failure_audit_signal_and_outcome_are_atomic(): void
    {
        $input = $this->report('danger');
        $effects = storage_path('danger.effects');
        $before = $this->effects();
        $failed = $this->invoke($input + ['crisis_fixture' => true, 'crisis_unknown' => true, 'effects' => $effects, 'fail_remember' => true]);
        self::assertSame(503, $failed['status']);
        self::assertSame($before, $this->effects());
        $first = $this->invoke($input + ['crisis_fixture' => true, 'effects' => $effects]);
        self::assertSame(200, $first['status'], json_encode($first));
        self::assertSame("crisis\n", file_get_contents($effects));
        self::assertSame(1, DB::table('carrier_outbox')->where('name', 'moderation.crisis.manual_required')->count());
        self::assertCount(1, $this->scope(fn () => app(AuditReadFeed::class)->forAction('moderation.crisis.manual_without_ai')));
        self::assertSame(200, $this->invoke($input)['status']);
    }

    public function test_ambient_wire_commands_refuse_before_any_identity_or_provider_io(): void
    {
        foreach ([$this->report(), $this->prescreen()] as $input) {
            $result = $this->invoke($input + ['ambient' => true]);
            self::assertSame([503, []], [$result['status'], $result['reads']]);
        }
        self::assertSame(0, DB::table('mod_wire_admissions')->count());
    }

    public function test_current_moderator_revoke_policy_and_newer_revision_refuse_stale_wire_replay(): void
    {
        $input = $this->prescreen();
        $provider = ['provider' => 'allow', 'effects' => storage_path('authority.effects')];
        $allowed = $this->invoke($input + $provider);
        $revoke = $this->input('verdicts/revoke', ['prescreen_id' => $allowed['body']['data']['result']['prescreen_id'], 'reason' => 'withdraw']);
        $done = $this->invoke($revoke);
        self::assertSame(200, $done['status']);
        self::assertSame(403, $this->invoke($revoke + ['moderator' => false])['status']);
        self::assertSame(403, $this->invoke($input + $provider)['status']);
        $newer = $input;
        $newer['envelope']['operation_id'] = (string) Str::uuid7();
        $newer['envelope']['payload']['object_revision'] = 2;
        self::assertSame(200, $this->invoke($newer + $provider)['status']);
        self::assertSame('stale_revision', $this->invoke($input + $provider)['body']['code']);
        $policy = $newer;
        $policy['envelope']['payload']['policy_version'] = 2;
        self::assertSame('stale_revision', $this->invoke($policy + $provider)['body']['code']);
        self::assertSame(1, DB::table('carrier_outbox')->where('name', 'moderation.verdict.revoked')->count());
    }

    public function test_lost_optional_report_handoff_retains_started_custody_and_human_reporting_without_redispatch(): void
    {
        $input = $this->report('danger');
        $effects = storage_path('lost-crisis.effects');
        $this->killed($input + ['crisis_fixture' => true, 'effects' => $effects, 'lose_external' => true]);
        self::assertSame(0, DB::table('mod_wire_commands')->count());
        $first = $this->invoke($input + ['crisis_fixture' => true, 'effects' => $effects]);
        self::assertSame(200, $first['status']);
        self::assertSame("crisis\n", file_get_contents($effects));
        self::assertSame(1, DB::table('carrier_outbox')->where('name', 'moderation.crisis.manual_required')->count());
        self::assertSame('started', $this->scope(fn () => ReportPreparation::query()->firstOrFail()->preparation));
        self::assertSame(200, $this->invoke($input)['status']);
    }

    private function report(string $reason = 'spam'): array
    {
        return $this->input('reports/submit', ['subject_type' => 'mkt_listings', 'subject_id' => (string) Str::uuid7(),
            'content_hash' => hash('sha256', 'body'), 'reason_code' => $reason]);
    }

    private function prescreen(string $object = 'post-command'): array
    {
        return $this->input('prescreen/request', ['owner' => 'community', 'object_type' => 'post', 'object_id' => $object,
            'object_revision' => 1, 'content_hash' => hash('sha256', 'body'), 'snapshot' => ['body' => 'body'],
            'age_band' => 'teen', 'surface' => 'school_community', 'minor_surface' => true, 'school_id' => $this->school]);
    }

    private function input(string $path, array $payload): array
    {
        return ['path' => '/internal/v1/'.$path, 'caller' => 'community', 'bearer' => $this->bearer, 'envelope' => [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
            'actor_credential' => $this->actor, 'reason' => null, 'expected_revision' => null,
            'scope' => ['type' => 'school', 'owner' => 'moderation', 'id' => $this->school, 'purpose' => str_replace(['-', '/'], ['_', '.'], $path)],
            'payload' => $payload,
        ]];
    }

    private function worker(array $input): Process
    {
        $runtime = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR)['moderation'];
        $env = array_replace(getenv(), $this->workerEnvironment, ['EDUFY_TEST_PROVIDERS' => '', 'EDUFY_TEST_APP' => base_path(),
            'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'], 'DB_SCHEMA' => 'moderation',
            'EDUFY_TEST_DB_OWNER' => $runtime['database_owner'], 'EDUFY_TEST_DATABASE' => 'guarded']);
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/Fixtures/command-durability.php', json_encode($input, JSON_THROW_ON_ERROR)], dirname(base_path(), 2), $env);
        $process->setTimeout(30);

        return $process;
    }

    private function invoke(array $input): array
    {
        $worker = $this->worker($input);
        $worker->mustRun();
        $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('moderation_runtime', $result['login']);
        self::assertSame(0, $result['transaction_level']);
        foreach ($result['reads'] as $read) {
            self::assertSame(0, $read['transaction_level']);
        }
        $record = $result;
        unset($record['body']['correlation_id']);
        $evidenceDirectory = dirname(base_path(), 2).'/storage/hybrid/moderation-durable-command-runtime';
        if (! is_dir($evidenceDirectory) && ! @mkdir($evidenceDirectory, 0775, true) && ! is_dir($evidenceDirectory)) {
            self::fail('Cannot create command runtime evidence directory: '.$evidenceDirectory);
        }
        file_put_contents($evidenceDirectory.'/runtime-'.getenv('TEST_RUN_ID').'.jsonl',
            json_encode(['path' => $input['path'], 'result' => $record], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);

        return $result;
    }

    private function killed(array $input): void
    {
        $worker = $this->worker($input);
        try {
            $worker->run();
        } catch (ProcessSignaledException) {
            // The assertion proves actual SIGKILL, not an ordinary clean exit.
        }
        self::assertTrue($worker->hasBeenSignaled(), $worker->getErrorOutput().$worker->getOutput());
        self::assertSame(SIGKILL, $worker->getTermSignal());
    }

    private function await(callable $ready, Process $worker): void
    {
        $deadline = microtime(true) + 10;
        while (! $ready()) {
            if (! $worker->isRunning() || microtime(true) > $deadline) {
                self::fail('Command process barrier failed: '.$worker->getErrorOutput().$worker->getOutput());
            }
            usleep(10_000);
        }
    }

    private function issueActor(string $account): string
    {
        return $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/moderation-command-actor.php', ['account' => $account])['actor_credential'];
    }

    private function scope(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }

    private function effects(): string
    {
        return $this->scope(fn () => json_encode([Report::query()->orderBy('id')->get()->toArray(), HeldContent::query()->orderBy('id')->get()->toArray(),
            DB::table('carrier_outbox')->orderBy('id')->get()->toArray(),
            app(AuditReadFeed::class)->forAction('moderation.prescreen.committed'),
            app(AuditReadFeed::class)->forAction('moderation.verdict.revoked'),
            app(AuditReadFeed::class)->forAction('moderation.crisis.manual_without_ai')], JSON_THROW_ON_ERROR));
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
