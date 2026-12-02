<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Files\Domain\Models\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';

/** Real owner app/registry/SQL/Identity. CommandPermission is an explicitly limited object-authority double. */
final class FilesCommandRuntimeTest extends ServiceTestCase
{
    private OwnerApplications $owners;

    private array $environment = [];

    private array $workerEnv;

    private string $school;

    private string $account;

    private string $actor;

    private string $bearer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->assertSame('files_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $canonical = DB::selectOne("SELECT pg_get_userbyid(proowner) AS owner, prosecdef AS definer FROM pg_proc WHERE oid = 'identity.assert_canonical_reference_v1(uuid)'::regprocedure");
        $this->assertSame('identity_k1', $canonical->owner);
        $this->assertTrue($canonical->definer, 'Runtime proof requires the real K1 function, never the module canonical double.');
        $this->school = (string) Str::uuid7();
        $this->account = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR)[0];
        $this->owners = new OwnerApplications;
        $runtimes = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR);
        $runtimes['files'] = ['username' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'password' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'database_owner' => getenv('DB_USERNAME')];
        $this->env('EDUFY_TEST_RUNTIME_APPS', json_encode($runtimes, JSON_THROW_ON_ERROR));
        $identitySecret = bin2hex(random_bytes(24));
        $identity = $this->owners->serve('identity', [['caller' => 'files', 'sha256' => hash('sha256', $identitySecret),
            'testing' => true, 'operations' => ['identity.principals.validate']]]);
        $this->actor = $this->issueActor($this->account);
        $this->bearer = bin2hex(random_bytes(24));
        $operations = array_column(json_decode(file_get_contents(dirname(base_path(), 2).'/contracts/files/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR)['operations'], 'id');
        $credentials = array_map(fn (string $caller): array => ['caller' => $caller, 'sha256' => hash('sha256', $this->bearer),
            'testing' => true, 'operations' => $operations], ['school', 'content']);
        // Callers use different bearer digests; the caller namespace is authenticated, never taken from fixture payload.
        $credentials[1]['sha256'] = hash('sha256', $this->bearer.'content');
        $this->workerEnv = [
            'EDUFY_TEST_WIRE_CREDENTIALS' => json_encode($credentials, JSON_THROW_ON_ERROR),
            'FILES_WIRE_IDENTITY_URL' => $identity, 'FILES_WIRE_IDENTITY_CREDENTIAL' => $identitySecret,
        ];
    }

    protected function tearDown(): void
    {
        $this->owners->stop();
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        // No migration or business work after this restoration. DDL proofs live in FilesCommandMigrationTest.
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_all_seven_bound_commands_replay_immutable_outcomes_in_fresh_owner_processes(): void
    {
        $a = $this->file();
        $b = $this->file();
        $object = (string) Str::uuid7();
        $objectPayload = ['attachable_type' => 'att_files', 'attachable_id' => $object];
        $cases = [
            ['/internal/v1/uploads/create', 'uploads.create', $this->upload()],
            ['/internal/v1/attachments/prepare', 'attachments.prepare', ['target_type' => 'note', 'target_id' => $object, 'file_version_ids' => [$a]]],
            ['/internal/v1/attach-file/attach', 'attach_file.attach', $objectPayload + ['file_id' => $a]],
            ['/internal/v1/replace-attachments/replace', 'replace_attachments.replace', $objectPayload + ['file_ids' => [$a, $b]]],
            ['/internal/v1/archive-attachments/archive', 'archive_attachments.archive', $objectPayload],
            ['/internal/v1/archive-attachments/archive-file-if-archived', 'archive_attachments.archive_file_if_archived', $objectPayload + ['file_id' => $a]],
            ['/internal/v1/archive-attachments/release-expired', 'archive_attachments.release_expired', $objectPayload],
        ];
        foreach ($cases as [$path, $purpose, $payload]) {
            $input = $this->input($path, $purpose, $payload);
            $first = $this->invoke($input);
            $this->assertSame(200, $first['status'], json_encode($first));
            $before = $this->effects();
            $again = $this->invoke($input);
            $this->assertNotSame($first['pid'], $again['pid']);
            $this->assertEquals($first['body'], $again['body']);
            $this->assertSame('true', $again['headers']['Edufy-Idempotent-Replay'] ?? null);
            $this->assertSame($before, $this->effects());
            $this->assertAuthorityOutsideLocks($again, $purpose !== 'uploads.create');
        }
        $this->assertSame(7, DB::table('att_wire_commands')->count());
        $this->assertSame(1, DB::table('att_uploads')->count());
        $this->assertSame(1, DB::table('att_prepared_attachments')->count());
        $this->assertSame(2592000, (int) DB::selectOne('SELECT min(extract(epoch FROM retain_until - created_at)) AS seconds FROM att_wire_commands')->seconds);
        $stored = json_encode(DB::table('att_wire_commands')->get()->all());
        $this->assertStringNotContainsString($this->actor, $stored);
        $this->assertStringNotContainsString('actor_credential', $stored);
    }

    public function test_two_concurrent_owner_processes_share_upload_and_prepare_results_and_bind_body_and_caller(): void
    {
        $upload = $this->input('/internal/v1/uploads/create', 'uploads.create', $this->upload());
        $this->concurrent($upload);
        $prepared = $this->input('/internal/v1/attachments/prepare', 'attachments.prepare', [
            'target_type' => 'note', 'target_id' => (string) Str::uuid7(), 'file_version_ids' => [$this->file()],
        ]);
        $this->concurrent($prepared);
        $this->assertSame(1, DB::table('att_uploads')->count());
        $this->assertSame(1, DB::table('att_prepared_attachments')->count());
        $this->assertSame(2, DB::table('att_wire_commands')->count());
        foreach ([$upload, $prepared] as $input) {
            $changed = $input;
            if ($input['path'] === '/internal/v1/uploads/create') {
                $changed['envelope']['payload']['sha256'] = hash('sha256', 'other');
            } else {
                $changed['envelope']['payload']['file_version_ids'] = [];
            }
            $conflict = $this->invoke($changed);
            $this->assertSame([409, 'idempotency_conflict'], [$conflict['status'], $conflict['body']['code']]);
            $other = $input;
            $other['caller'] = 'content';
            $other['bearer'] = $this->bearer.'content';
            $result = $this->invoke($other);
            $this->assertSame(200, $result['status'], json_encode($result));
            $this->assertArrayNotHasKey('Edufy-Idempotent-Replay', $result['headers']);
        }
        $this->assertSame(2, DB::table('att_uploads')->count());
        $this->assertSame(2, DB::table('att_prepared_attachments')->count());
        $this->assertSame(4, DB::table('att_wire_commands')->count());
    }

    public function test_sigkill_after_owner_commit_before_response_replays_the_same_local_effect_and_result(): void
    {
        foreach ([
            $this->input('/internal/v1/uploads/create', 'uploads.create', $this->upload()),
            $this->input('/internal/v1/attachments/prepare', 'attachments.prepare', ['target_type' => 'note', 'target_id' => (string) Str::uuid7(), 'file_version_ids' => [$this->file()]]),
        ] as $input) {
            $evidence = storage_path('app/testing/committed-'.$input['envelope']['operation_id'].'.json');
            $worker = $this->worker($input + ['kill_after_commit' => true, 'commit_evidence' => $evidence]);
            try {
                $worker->run();
            } catch (ProcessSignaledException $error) {
                $this->assertSame(SIGKILL, $error->getProcess()->getTermSignal());
            }
            $this->assertTrue($worker->hasBeenSignaled(), $worker->getErrorOutput().$worker->getOutput());
            $this->assertSame(SIGKILL, $worker->getTermSignal());
            $committed = json_decode(file_get_contents($evidence), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('files_runtime', $committed['login']);
            $before = $this->effects();
            $retry = $this->invoke($input);
            $this->assertSame(200, $retry['status']);
            $this->assertEquals($committed['body'], $retry['body']);
            $this->assertSame('true', $retry['headers']['Edufy-Idempotent-Replay']);
            $this->assertSame($before, $this->effects());
            $this->record('sigkill', ['committed' => $committed, 'retry' => $retry]);
        }
    }

    public function test_every_replay_checks_current_real_identity_actor_object_authority_and_tenant(): void
    {
        $input = $this->input('/internal/v1/attachments/prepare', 'attachments.prepare', [
            'target_type' => 'note', 'target_id' => (string) Str::uuid7(), 'file_version_ids' => [$this->file()],
        ]);
        $input['envelope']['expected_revision'] = 1;
        $first = $this->invoke($input);
        $this->assertSame(200, $first['status']);
        $refreshed = $input;
        $refreshed['envelope']['actor_credential'] = $this->issueActor($this->account);
        $refreshed['revision'] = 2; // stale original revision does not prevent authorized result access.
        $again = $this->invoke($refreshed);
        $this->assertSame(200, $again['status']);
        $this->assertEquals($first['body'], $again['body']);
        $denied = [];
        $denied[] = array_replace($input, ['allow' => false]);
        $wrongActor = $input;
        $wrongActor['envelope']['actor_credential'] = $this->issueActor(json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true)[1]);
        $denied[] = $wrongActor;
        $forged = $input;
        $forged['envelope']['actor_credential'] = 'forged-actor';
        $denied[] = $forged;
        $tenant = $input;
        $tenant['envelope']['scope']['id'] = (string) Str::uuid7();
        $denied[] = $tenant;
        foreach ($denied as $attempt) {
            $result = $this->invoke($attempt);
            $this->assertSame(403, $result['status'], json_encode($result));
            $this->assertArrayNotHasKey('data', $result['body']);
        }
        $fresh = $refreshed;
        $fresh['envelope']['operation_id'] = (string) Str::uuid7();
        $this->assertSame(403, $this->invoke($fresh)['status'], 'fresh mutation requires the expected object revision');
        // A new tenant cannot borrow the real file even if this named permission double is made to allow that tenant.
        $tenant['school'] = $tenant['envelope']['scope']['id'];
        $tenant['envelope']['operation_id'] = (string) Str::uuid7();
        $this->assertSame(404, $this->invoke($tenant)['status']);
        $stored = DB::table('att_wire_commands')->where('operation_id', $input['envelope']['operation_id'])->first();
        $retained = $input;
        $retained['clock'] = (new \DateTimeImmutable($stored->retain_until))->modify('+1 day')->format(DATE_ATOM);
        $later = $this->invoke($retained);
        $this->assertSame(200, $later['status']);
        $this->assertEquals($first['body'], $later['body']);
        $this->assertGreaterThan(new \DateTimeImmutable($stored->retain_until), new \DateTimeImmutable($later['clock']));
        $this->assertAuthorityOutsideLocks($later, true);
        $revoked = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/crisis-inbox.php',
            ['action' => 'revoke', 'parent' => $this->account, 'blocked' => true]);
        $this->assertSame(1, $revoked['updated']);
        $this->assertSame(403, $this->invoke($input)['status'], 'actual Identity revocation denies an already stored outcome');
        $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/crisis-inbox.php',
            ['action' => 'revoke', 'parent' => $this->account, 'blocked' => false]);
    }

    public function test_transient_unknown_rolls_back_effect_and_outcome_and_terminal_rejection_rolls_back_partial_effect(): void
    {
        $file = $this->file();
        $object = (string) Str::uuid7();
        $payload = ['attachable_type' => 'att_files', 'attachable_id' => $object];
        foreach ([
            $this->input('/internal/v1/uploads/create', 'uploads.create', $this->upload()),
            $this->input('/internal/v1/attachments/prepare', 'attachments.prepare', ['target_type' => 'note', 'target_id' => $object, 'file_version_ids' => [$file]]),
            $this->input('/internal/v1/attach-file/attach', 'attach_file.attach', $payload + ['file_id' => $file]),
        ] as $input) {
            $before = $this->effects();
            $unknown = $this->invoke($input + ['fail_remember' => true]);
            $this->assertSame([503, 'unknown'], [$unknown['status'], $unknown['body']['outcome']]);
            $this->assertSame($before, $this->effects());
            $this->assertSame(0, DB::table('att_wire_commands')->where('operation_id', $input['envelope']['operation_id'])->count());
            $this->assertSame(200, $this->invoke($input)['status']);
        }
        $archive = $this->input('/internal/v1/archive-attachments/archive', 'archive_attachments.archive', $payload);
        $this->assertSame(200, $this->invoke($archive)['status']);
        $before = $this->inSchool(fn () => File::query()->findOrFail($file)->getAttributes());
        $release = $this->input('/internal/v1/archive-attachments/release-expired', 'archive_attachments.release_expired', $payload);
        $rejected = $this->invoke($release + ['fail_release' => true]);
        $this->assertSame([409, 'conflict'], [$rejected['status'], $rejected['body']['code']]);
        $this->assertSame($before, $this->inSchool(fn () => File::query()->findOrFail($file)->getAttributes()));
        $retry = $this->invoke($release);
        $this->assertEquals($rejected['body'], $retry['body']);
        $this->assertSame('true', $retry['headers']['Edufy-Idempotent-Replay']);
        $this->assertSame($before, $this->inSchool(fn () => File::query()->findOrFail($file)->getAttributes()));
    }

    private function concurrent(array $input): void
    {
        $barrier = storage_path('app/testing/barrier-'.Str::uuid7());
        $a = $this->worker($input + ['barrier' => $barrier]);
        $b = $this->worker($input + ['barrier' => $barrier]);
        $a->start();
        $b->start();
        try {
            $deadline = microtime(true) + 10;
            while (count(glob($barrier.'.*')) !== 2 && microtime(true) < $deadline) {
                usleep(10_000);
            }
            $this->assertCount(2, glob($barrier.'.*'), $a->getErrorOutput().$b->getErrorOutput());
            touch($barrier);
            $a->wait();
            $b->wait();
            $this->assertTrue($a->isSuccessful(), $a->getErrorOutput().$a->getOutput());
            $this->assertTrue($b->isSuccessful(), $b->getErrorOutput().$b->getOutput());
            $left = json_decode($a->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $right = json_decode($b->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertNotSame($left['pid'], $right['pid']);
            $this->assertContains(200, [$left['status'], $right['status']], json_encode([$left, $right]));
            $completed = [];
            foreach ([$left, $right] as $response) {
                $this->assertAuthorityOutsideLocks($response, $input['path'] !== '/internal/v1/uploads/create');
                if ($response['status'] === 409) {
                    $this->assertSame(['conflict', 'command_in_progress', 'unknown', true, '1'],
                        [$response['body']['code'], $response['body']['details'][0]['reason'], $response['body']['outcome'],
                            $response['body']['retryable'], $response['headers']['Retry-After']]);
                    $response = $this->invoke($input);
                }
                $this->assertSame(200, $response['status'], json_encode($response));
                $completed[] = $response;
            }
            $this->assertEquals($completed[0]['body'], $completed[1]['body']);
            $this->assertSame(1, count(array_filter($completed, fn (array $r): bool => isset($r['headers']['Edufy-Idempotent-Replay']))));
            $this->record('concurrent', ['left' => $left, 'right' => $right]);
        } finally {
            $a->stop();
            $b->stop();
        }
    }

    private function worker(array $input): Process
    {
        $runtime = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR)['files'];
        $env = array_replace(getenv(), $this->workerEnv, ['EDUFY_TEST_PROVIDERS' => '', 'EDUFY_TEST_APP' => base_path(),
            'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'], 'DB_SCHEMA' => 'files',
            'EDUFY_TEST_DB_OWNER' => $runtime['database_owner'], 'EDUFY_TEST_DATABASE' => 'guarded']);
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/Fixtures/command-durability.php', json_encode($input, JSON_THROW_ON_ERROR)], dirname(base_path(), 2), $env);
        $process->setTimeout(30);

        return $process;
    }

    private function invoke(array $input): array
    {
        $process = $this->worker($input);
        $process->mustRun();
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('files_runtime', $result['login']);
        $this->assertSame(0, $result['transaction_level']);
        $this->record($input['path'], $result);

        return $result;
    }

    private function input(string $path, string $purpose, array $payload): array
    {
        return ['path' => $path, 'caller' => 'school', 'bearer' => $this->bearer, 'school' => $this->school, 'envelope' => [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
            'actor_credential' => $this->actor, 'reason' => null, 'expected_revision' => null,
            'scope' => ['type' => 'school', 'owner' => 'files', 'id' => $this->school, 'purpose' => $purpose], 'payload' => $payload,
        ]];
    }

    private function upload(): array
    {
        return ['purpose' => 'document', 'content_type' => 'text/plain', 'size_bytes' => 4, 'sha256' => hash('sha256', 'abcd')];
    }

    private function file(): string
    {
        return $this->inSchool(fn () => File::factory()->create(['school_id' => $this->school,
            'uploaded_by' => $this->account, 'sha256' => hash('sha256', 'fixture')])->id);
    }

    private function effects(): string
    {
        return json_encode($this->inSchool(fn (): array => [
            'files' => File::query()->orderBy('id')->get()->map(fn (File $f): array => $f->getAttributes())->all(),
            'uploads' => DB::table('att_uploads')->orderBy('id')->get()->all(),
            'prepared' => DB::table('att_prepared_attachments')->orderBy('id')->get()->all(),
            'lines' => DB::table('att_prepared_attachment_files')->orderBy('id')->get()->all(),
            'commands' => DB::table('att_wire_commands')->orderBy('caller_service')->orderBy('operation_id')->get()->all(),
        ]), JSON_THROW_ON_ERROR);
    }

    private function inSchool(callable $body): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $body);
    }

    private function issueActor(string $account): string
    {
        $issued = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/government-export-actor.php', ['account' => $account]);
        $this->assertSame('identity_runtime', $issued['login']);

        return $issued['actor_credential'];
    }

    private function assertAuthorityOutsideLocks(array $result, bool $actorRequired): void
    {
        $this->assertSame('files_runtime', $result['login']);
        if ($actorRequired) {
            $this->assertNotEmpty($result['identity_reads']);
            $this->assertNotEmpty($result['permission_reads']);
        }
        foreach ([...$result['identity_reads'], ...$result['permission_reads']] as $read) {
            $this->assertSame(0, $read['transaction_level']);
        }
    }

    private function env(string $key, string $value): void
    {
        $this->environment[$key] ??= getenv($key);
        putenv($key.'='.$value);
    }

    private function record(string $scenario, array $data): void
    {
        $dir = dirname(base_path(), 2).'/storage/hybrid/files-durable-command-runtime';
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($dir.'/runtime-'.getenv('TEST_RUN_ID').'.jsonl', json_encode(['scenario' => $scenario, 'data' => $data], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
    }
}
