<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Vetting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Government\Application\Ports\Identity\AccountReader;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Domain\Models\VettingApprovalIntent;
use Government\Infrastructure\Clients\Files\ReviewerPrepareClient;
use Government\Infrastructure\Clients\Identity\HttpIdentityAccountReader;
use Government\Infrastructure\Clients\Identity\ReviewerPrincipalValidator;
use Government\Presentation\Internal\ReviewerAdmissionController;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Utils;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Real three-owner SQL LOGINs/HTTP/current Identity and callback. Prescreen/staging are explicit committed fixtures. */
final class ReviewerPreparationOwnerTest extends ServiceTestCase
{
    private OwnerApplications $owners;

    private array $environment = [];

    private array $filesEnv;

    private array $governmentEnv;

    private array $filesCredentials;

    private array $governmentCredentials;

    private string $reviewer;

    private string $candidate;

    private MinistryStaffVerification $v;

    private array $login;

    private string $identityUrl;

    private string $governmentUrl;

    private string $filesUrl;

    private string $identityBearer;

    private string $filesBearer;

    private string $governmentBearer;

    private array $before;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
        [$this->reviewer, $this->candidate] = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $ministry = Ministry::factory()->create();
        $this->owners = new OwnerApplications;
        $runtimes = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR);
        $runtimes['government'] = ['username' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'password' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'database_owner' => getenv('DB_USERNAME')];
        $this->env('EDUFY_TEST_RUNTIME_APPS', json_encode($runtimes, JSON_THROW_ON_ERROR));
        $this->identityBearer = bin2hex(random_bytes(24));
        $this->filesBearer = bin2hex(random_bytes(24));
        $this->governmentBearer = bin2hex(random_bytes(24));
        $callback = bin2hex(random_bytes(24));
        $governmentAddress = OwnerApplications::address();
        $this->identityUrl = $this->owners->serve('identity', array_map(fn ($caller) => ['caller' => $caller,
            'sha256' => hash('sha256', $this->identityBearer.($caller === 'files' ? 'files' : '')), 'testing' => true,
            'operations' => $caller === 'files' ? ['identity.principals.validate'] : ['identity.principals.validate', 'identity.account_reader.exists', 'identity.account_reader.is_platform_administrator',
                'identity.platform_administrator_directory.administrator_ids']], ['government', 'files']), [
                    'IDENTITY_GOVERNMENT_URL' => 'http://'.$governmentAddress, 'IDENTITY_GOVERNMENT_CREDENTIAL' => $this->governmentBearer,
                    'EDUFY_REVIEWER_RELAY_HTTP' => '1',
                    'EDUFY_TEST_PROVIDERS' => dirname(base_path(), 2).'/modules/identity/Identity/tests/Fixtures/government-reviewer-admission.php',
                ]);
        $this->filesEnv = ['FILES_WIRE_IDENTITY_URL' => $this->identityUrl, 'FILES_WIRE_IDENTITY_CREDENTIAL' => $this->identityBearer.'files',
            'FILES_WIRE_GOVERNMENT_URL' => 'http://'.$governmentAddress, 'FILES_WIRE_GOVERNMENT_CREDENTIAL' => $callback];
        $this->filesCredentials = [['caller' => 'government', 'sha256' => hash('sha256', $this->filesBearer), 'testing' => true,
            'operations' => ['files.attachments.prepare', 'files.attachments.status']]];
        $this->filesUrl = $this->owners->serve('files', $this->filesCredentials, $this->filesEnv);
        $this->governmentEnv = ['GOVERNMENT_IDENTITY_URL' => $this->identityUrl, 'GOVERNMENT_IDENTITY_CREDENTIAL' => $this->identityBearer,
            'GOVERNMENT_FILES_URL' => $this->filesUrl, 'GOVERNMENT_FILES_CREDENTIAL' => $this->filesBearer];
        $this->governmentCredentials = [
            ['caller' => 'identity', 'sha256' => hash('sha256', $this->governmentBearer), 'testing' => true,
                'operations' => ['government.vetting.approve', 'government.vetting.approval_status']],
            ['caller' => 'files', 'sha256' => hash('sha256', $callback), 'testing' => true, 'operations' => ['government.visibility.check']],
        ];
        $this->governmentUrl = $this->owners->serve('government', $this->governmentCredentials, $this->governmentEnv, $governmentAddress);
        config()->set('government.wire.credentials', $this->governmentCredentials);
        foreach ($this->governmentEnv as $k => $value) {
            $this->env($k, $value);
        }
        $this->login = $this->identity('setup');
        $this->assertSame('identity_runtime', $this->login['login']);
        $file = $this->files('accept', ['ministry' => $ministry->id]);
        $this->assertSame('files_runtime', $file['login']);
        $this->assertSame($file['sha256'], $file['bytes_sha256']);
        $this->v = MinistryStaffVerification::factory()->create(['user_id' => $this->candidate, 'submitted_by' => $this->candidate,
            'ministry_id' => $ministry->id, 'basis_file_id' => $file['file'],
            'status' => 'in_review', 'basis_revision' => 0, 'prescreen_completed' => true]);
        $this->before = $this->counts();
        config()->set('database.connections.prepare_probe', config('database.connections.pgsql'));
        $this->assertFalse(class_exists('Files\\Domain\\Models\\File'));
        $this->assertFalse(class_exists('Identity\\Domain\\Models\\User'));
    }

    protected function tearDown(): void
    {
        $this->owners->stop();
        DB::disconnect('prepare_probe');
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_actual_login_relay_exact_durable_snapshot_and_authorized_status_without_domain_effect(): void
    {
        $pair = $this->identity('issue');
        $s = CallContext::uuid();
        $this->assertSame('absent', $this->send($pair, $s, true)['body']['data']['result']['state']);
        $browser = new Client(['http_errors' => false, 'cookies' => new CookieJar]);
        $csrf = json_decode((string) $browser->get($this->identityUrl.'/identity/csrf')->getBody(), true)['csrf_token'];
        $this->assertSame(200, $browser->post($this->identityUrl.'/identity/login', ['headers' => ['X-CSRF-TOKEN' => $csrf],
            'json' => ['email' => $this->login['email'], 'password' => $this->login['password']]])->getStatusCode());
        $csrf = json_decode((string) $browser->get($this->identityUrl.'/identity/csrf')->getBody(), true)['csrf_token'];
        $body = ['operation_id' => $s, 'verification_id' => $this->v->id, 'ministry_id' => $this->v->ministry_id,
            'expected_revision' => 0, 'basis_verified' => true, 'review_notes' => 'reviewed exact documentary basis'];
        $reply = $browser->post($this->identityUrl.'/identity/government/vetting/approve',
            ['headers' => ['X-CSRF-TOKEN' => $csrf], 'json' => $body]);
        $diagnostic = ['reply' => json_decode((string) $reply->getBody(), true),
            'intents' => VettingApprovalIntent::query()->get()->map->attributesToArray()->all(), 'files' => $this->files('inspect')];
        $this->record('positive-checkpoint', $diagnostic);
        $this->assertSame(501, $reply->getStatusCode(), json_encode($diagnostic));
        $intent = VettingApprovalIntent::query()->firstOrFail();
        $this->assertSame([$s, $this->reviewer, $this->v->id, $this->v->ministry_id, 0, [$this->v->basis_file_id], 'prepared'],
            [$intent->operation_id, $intent->actor_account_id, $intent->verification_id, $intent->ministry_id, $intent->basis_revision, $intent->file_version_ids, $intent->state]);
        $this->assertSame($this->v->request_id, $intent->snapshot['request_id']);
        $this->assertSame('prepared', $this->send($pair, $s, true)['body']['data']['result']['state']);
        $this->assertSame(501, $this->send($pair, $s, notes: $body['review_notes'])['status']);
        $actual = $this->files('inspect');
        $this->assertCount(1, $actual['receipts']);
        $receipt = $actual['receipts'][0];
        $this->assertSame([$intent->prepared_operation_id, 'government', $this->reviewer, 'ministry_staff_verification', $this->v->id,
            'ministry', $this->v->ministry_id, 'attachments.prepare', 0, [$this->v->basis_file_id]],
            [$receipt['operation_id'], $receipt['caller_service'], $receipt['actor_account_id'], $receipt['object_type'], $receipt['object_id'],
                $receipt['scope_type'], $receipt['scope_id'], $receipt['purpose'], $receipt['expected_object_revision'], $receipt['versions']]);
        $this->assertSame($intent->prepare_input_hash, $actual['commands'][0]['input_hash']);
        $this->assertSame($this->before, $this->counts());
        $stored = json_encode([$intent->attributesToArray(), $actual], JSON_THROW_ON_ERROR);
        foreach ([$pair['g'], $pair['f'], $this->login['password'], $csrf, $this->governmentBearer, $this->filesBearer, $this->identityBearer] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        $this->record('T08', ['operation' => $s, 'prepared' => $intent->prepared_operation_id, 'exact_receipt' => $receipt,
            'hash_matches' => true, 'secrets_absent' => true, 'domain_effects_unchanged' => true]);
    }

    public function test_concurrent_same_s_reuses_one_p_and_changed_input_actor_and_scope_cannot_adopt_it(): void
    {
        $pair = $this->identity('issue');
        $s = CallContext::uuid();
        $client = new Client(['http_errors' => false]);
        $options = ['headers' => $this->headers($pair), 'json' => $this->envelope($pair, $s)];
        $responses = Utils::unwrap([$client->postAsync($this->governmentUrl.'/internal/v1/vetting/approve', $options),
            $client->postAsync($this->governmentUrl.'/internal/v1/vetting/approve', $options)]);
        foreach ($responses as $response) {
            $this->assertContains($response->getStatusCode(), [501, 503]);
        }
        $this->assertSame(501, $this->send($pair, $s)['status']);
        $this->assertSame(1, VettingApprovalIntent::query()->count());
        $this->assertCount(1, $this->files('inspect')['receipts']);
        $p = VettingApprovalIntent::query()->firstOrFail()->prepared_operation_id;
        $this->assertSame(409, $this->send($pair, $s, notes: 'changed input')['status']);
        $other = $this->identity('new')['account'];
        $this->assertSame(403, $this->send($this->identity('issue', ['account' => $other]), $s)['status']);
        $this->assertSame(403, $this->send($pair, $s, change: ['scope' => ['id' => CallContext::uuid()]])['status']);
        $this->assertSame(409, $this->send($pair, $s, change: ['expected_revision' => 1])['status']);
        $this->assertSame($p, VettingApprovalIntent::query()->firstOrFail()->prepared_operation_id);
        $this->assertSame($this->before, $this->counts());
    }

    public function test_lost_real_prepare_reply_requires_status_and_exact_p_retry_and_crash_preserves_unknown_custody(): void
    {
        $pair = $this->identity('issue');
        $s = CallContext::uuid();
        $calls = [];
        $this->filesTransport(function ($request, $response) use (&$calls): void {
            $calls[] = $request->getUri()->getPath();
            if (str_ends_with($request->getUri()->getPath(), '/prepare') && $response->getStatusCode() === 200) {
                throw new RequestException('Named lost reply after actual Files commit.', $request);
            }
        });
        $lost = $this->local($pair, $s);
        $this->assertSame([503, 'unknown'], [$lost['status'], $lost['body']['outcome']]);
        $intent = VettingApprovalIntent::query()->firstOrFail();
        $this->assertSame('prepare_unknown', $intent->state);
        $this->assertCount(1, $this->files('inspect')['receipts']);
        $this->assertSame('prepared', $this->send($pair, $s, true)['body']['data']['result']['state']);
        $this->assertSame(501, $this->local($pair, $s)['status']);
        $this->assertSame(['/internal/v1/attachments/prepare', '/internal/v1/attachments/status'], $calls);
        $this->assertSame($intent->prepared_operation_id, $intent->fresh()->prepared_operation_id);
        $crashS = CallContext::uuid();
        $worker = $this->worker('government', 'modules/government/Government/tests/Fixtures/reviewer-prepare-worker.php', [
            'envelope' => $this->envelope($pair, $crashS), 'bearer' => $this->governmentBearer, 'f' => $pair['f'],
        ], $this->governmentEnv + ['EDUFY_TEST_WIRE_CREDENTIALS' => json_encode($this->governmentCredentials)]);
        try {
            $worker->run();
        } catch (ProcessSignaledException) {
            // The real child was killed, with no serialized credential or fake terminal outcome.
        }
        $this->assertTrue($worker->hasBeenSignaled());
        $this->assertSame(SIGKILL, $worker->getTermSignal());
        $crashed = VettingApprovalIntent::query()->where('operation_id', $crashS)->firstOrFail();
        $this->assertSame('prepare_unknown', $crashed->state);
        $this->assertSame('prepared', $this->send($pair, $crashS, true)['body']['data']['result']['state']);
        $this->assertSame(501, $this->send($pair, $crashS)['status']);
        $this->assertCount(2, $this->files('inspect')['receipts']);
        $this->assertSame($this->before, $this->counts());
        $this->record('T09', ['actual_sigkill' => true, 'lost_reply_outcome' => 'unknown', 'old_p_preserved' => true, 'prepare_counts' => [1, 2]]);
    }

    public function test_actual_files_status_uses_the_prepare_execution_fence_and_absence_never_allocates_a_new_p(): void
    {
        $pair = $this->identity('issue');
        $p = CallContext::uuid();
        $barrier = storage_path('app/testing/prepare-'.$p);
        $prepare = (new CallContext($p, CallContext::uuid(), ReviewerPrepareClient::scope($this->v->ministry_id), $pair['f'], expectedRevision: 0))
            ->envelope(ReviewerPrepareClient::payload([$this->v->basis_file_id], $this->v->id), true);
        $worker = $this->worker('files', 'modules/files/Files/tests/Fixtures/reviewer-prepare.php', [
            'action' => 'wire', 'barrier' => $barrier, 'envelope' => $prepare, 'bearer' => $this->filesBearer,
        ], $this->filesEnv + ['EDUFY_TEST_WIRE_CREDENTIALS' => json_encode($this->filesCredentials)]);
        $worker->start();
        try {
            $deadline = microtime(true) + 10;
            while (! is_file($barrier.'.ready') && microtime(true) < $deadline && $worker->isRunning()) {
                usleep(10_000);
            }
            $this->assertFileExists($barrier.'.ready');
            $busy = $this->filesStatus($pair, $p);
            $this->assertSame([200, 'in_progress', null, null], [$busy['status'], $busy['body']['data']['result']['state'],
                $busy['body']['data']['result']['prepare_input_hash'], $busy['body']['data']['result']['expires_at']]);
        } finally {
            file_put_contents($barrier.'.release', 'release');
            $worker->wait();
        }
        $this->assertSame(0, $worker->getExitCode());
        $this->assertSame(200, json_decode($worker->getOutput(), true)['status']);
        $this->assertSame('prepared', $this->filesStatus($pair, $p)['body']['data']['result']['state']);
        $this->assertSame('absent', $this->filesStatus($pair, CallContext::uuid())['body']['data']['result']['state']);
        $this->assertSame(403, $this->filesStatus($this->identity('issue', ['account' => $this->candidate]), $p)['status']);
        $this->record('T10-fence', ['real_prepare_transaction_paused' => true, 'concurrent_status' => 'in_progress', 'after_commit' => 'prepared']);
    }

    public function test_full_owner_snapshot_changes_during_prepare_and_missing_version_reject_without_membership(): void
    {
        $pair = $this->identity('issue');
        foreach (['request_id', 'case_id', 'prescreen_completed', 'submitted_by'] as $field) {
            $original = $this->v->getAttributes()[$field] ?? null;
            $value = match ($field) {
                'basis_revision' => 1, 'prescreen_completed' => false, 'submitted_by' => $this->reviewer,
                'requested_until' => today()->addDays(10)->toDateString(), 'basis_reference', 'position' => 'changed documentary binding',
                default => CallContext::uuid(),
            };
            $this->filesTransport(function ($request, $response) use ($field, $value): void {
                if (str_ends_with($request->getUri()->getPath(), '/prepare') && $response->getStatusCode() === 200) {
                    DB::connection('prepare_probe')->table('idt_ministry_staff_verifications')->where('id', $this->v->id)->update([$field => $value]);
                }
            });
            $result = $this->local($pair, CallContext::uuid());
            $this->assertContains($result['status'], [403, 409], $field);
            DB::connection('prepare_probe')->table('idt_ministry_staff_verifications')->where('id', $this->v->id)->update([$field => $original]);
            $this->assertSame($this->before, $this->counts());
        }
        $missing = $this->files('accept', ['ministry' => $this->v->ministry_id]);
        $this->v = MinistryStaffVerification::factory()->create(['user_id' => $this->candidate, 'submitted_by' => $this->candidate,
            'status' => 'in_review', 'basis_revision' => 0, 'prescreen_completed' => true, 'basis_file_id' => $missing['file']]);
        $this->files('missing', ['file' => $missing['file']]);
        $this->assertSame(404, $this->send($pair, CallContext::uuid())['status']);
        $this->assertSame($this->before, $this->counts());
    }

    public function test_all_outbound_government_io_releases_row_locks_and_ambient_transaction_is_denied_before_io(): void
    {
        $pair = $this->identity('issue');
        $reads = 0;
        $probe = function () use (&$reads): void {
            $reads++;
            $this->assertSame(0, DB::transactionLevel());
            DB::connection('prepare_probe')->transaction(function ($connection): void {
                $this->assertNotEmpty($connection->select('SELECT id FROM idt_ministry_staff_verifications WHERE id = ? FOR UPDATE NOWAIT', [$this->v->id]));
                $connection->select('SELECT operation_id FROM gov_vetting_approval_intents WHERE verification_id = ? FOR UPDATE NOWAIT', [$this->v->id]);
            });
        };
        $this->identityTransport($probe);
        $this->filesTransport(before: function ($request) use ($probe): void {
            $probe();
            $wire = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            // Inspect the real outgoing request, but retain only the explicit nonsecret protocol fields.
            $redacted = array_intersect_key($wire, array_flip(['operation_id', 'causation_id', 'scope', 'expected_revision', 'reason', 'payload']));
            $intent = VettingApprovalIntent::query()->where('prepared_operation_id', $redacted['operation_id'])->firstOrFail();
            $this->assertSame($intent->operation_id, $redacted['causation_id']);
            $this->assertSame(ReviewerPrepareClient::scope($this->v->ministry_id), $redacted['scope']);
            $this->assertSame(0, $redacted['expected_revision']);
            $this->assertSame(ReviewerPrepareClient::payload([$this->v->basis_file_id], $this->v->id), $redacted['payload']);
            $this->assertArrayNotHasKey('actor_credential', $redacted);
            $this->record('T08-actual-request', $redacted + ['intent_committed_before_http' => true]);
        });
        $this->assertSame(501, $this->local($pair, CallContext::uuid())['status']);
        $this->assertSame(9, $reads, 'Initial and final G/F/admin/candidate plus Files prepare use real owner HTTP.');
        DB::transaction(function () use ($pair): void {
            $this->assertSame(503, $this->local($pair, CallContext::uuid())['status']);
        });
        $this->assertSame(9, $reads);
        $this->assertSame($this->before, $this->counts());
    }

    public function test_unknown_fenced_status_expiry_and_hash_conflict_preserve_the_original_intent(): void
    {
        $pair = $this->identity('issue');
        $s = CallContext::uuid();
        $this->filesTransport(function ($request, $response): void {
            if (str_ends_with($request->getUri()->getPath(), '/prepare') && $response->getStatusCode() === 200) {
                throw new RequestException('Named lost reply.', $request);
            }
        });
        $this->assertSame(503, $this->local($pair, $s)['status']);
        $intent = VettingApprovalIntent::query()->where('operation_id', $s)->firstOrFail();
        $probe = DB::connection('prepare_probe');
        foreach ([hash('sha256', "files\0government\0".$intent->prepared_operation_id), hash('sha256', "government\0identity\0".$s)] as $key) {
            $probe->beginTransaction();
            try {
                $probe->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 6051))', [$key]);
                $this->assertSame('prepare_unknown', $this->send($pair, $s, true)['body']['data']['result']['state']);
            } finally {
                $probe->rollBack();
            }
        }
        $this->filesTransport(function ($request): void {
            if (str_ends_with($request->getUri()->getPath(), '/status')) {
                throw new RequestException('Named loss of actual status reply.', $request);
            }
        });
        $unknownStatus = $this->local($pair, $s, true);
        $this->assertSame([503, 'unknown'], [$unknownStatus['status'], $unknownStatus['body']['outcome']]);
        $this->assertSame($intent->prepared_operation_id, $intent->fresh()->prepared_operation_id);
        $this->files('expire', ['p' => $intent->prepared_operation_id]);
        $this->assertSame('expired', $this->send($pair, $s, true)['body']['data']['result']['state']);
        $this->assertSame(409, $this->send($pair, $s)['status']);
        $this->assertSame($intent->prepared_operation_id, $intent->fresh()->prepared_operation_id);
        $this->filesTransport(before: function () use ($pair): void {
            $new = VettingApprovalIntent::query()->orderByDesc('created_at')->firstOrFail();
            $client = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
                new OwnerEndpoint('government', 'files', $this->filesUrl, $this->filesBearer, true));
            // Another actual command claims P with a different set; Government must compare its captured input hash.
            $result = $client->call('files.attachments.prepare', ReviewerPrepareClient::payload([], $this->v->id),
                new CallContext($new->prepared_operation_id, CallContext::uuid(), ReviewerPrepareClient::scope($this->v->ministry_id), $pair['f'], expectedRevision: 0));
            $this->assertTrue($result->ok());
        });
        $conflictS = CallContext::uuid();
        $this->assertSame(409, $this->local($pair, $conflictS)['status']);
        $this->assertSame('conflict', $this->send($pair, $conflictS, true)['body']['data']['result']['state']);
        $this->assertSame($this->before, $this->counts());
        $this->record('status-negative', ['files_and_government_fences' => 'prepare_unknown', 'expired' => true,
            'actual_hash_mismatch' => 'conflict', 'custody_preserved' => true]);
    }

    public function test_independent_named_resubmission_invalidates_the_captured_file_revision_and_case_binding(): void
    {
        $pair = $this->identity('issue');
        $newFile = $this->files('accept', ['ministry' => $this->v->ministry_id])['file'];
        $after = null;
        $this->filesTransport(function ($request, $response) use ($newFile, &$after): void {
            if (! str_ends_with($request->getUri()->getPath(), '/prepare') || $response->getStatusCode() !== 200) {
                return;
            }
            $basis = array_intersect_key($this->v->attributesToArray(), array_flip(['basis_kind', 'basis_reference', 'requested_until', 'position']));
            $basis['basis_file_id'] = $newFile;
            $basis['basis_reference'] = 'Explicit newly submitted documentary basis';
            $actual = $this->owners->run('government', 'modules/government/Government/tests/Fixtures/reviewer-prepare-worker.php', [
                'action' => 'resubmit', 'verification' => $this->v->id, 'reviewer' => $this->reviewer, 'candidate' => $this->candidate, 'basis' => $basis,
            ], $this->governmentEnv);
            $this->assertSame('government_runtime', $actual['login']);
            $this->assertSame(['in_review', 1, $newFile], [$actual['subject']['status'], $actual['subject']['basis_revision'], $actual['subject']['basis_file_id']]);
            $after = $this->counts();
        });
        $s = CallContext::uuid();
        $this->assertSame(409, $this->local($pair, $s)['status']);
        $this->assertSame($after, $this->counts(), 'Only the concurrent named resubmission emitted its expected local records.');
        $intent = VettingApprovalIntent::query()->where('operation_id', $s)->firstOrFail();
        $this->assertSame([0, [$this->v->basis_file_id]], [$intent->basis_revision, $intent->file_version_ids]);
        $this->assertSame('conflict', $this->send($pair, $s, true)['body']['data']['result']['state']);
        $this->assertSame(0, MinistryStaff::query()->count());
        $this->record('T11-resubmit', ['independent_login' => 'government_runtime', 'named_fsm' => true, 'stale_revision_denied' => true,
            'limits' => 'Legacy resubmit attachment replacement is an explicit no-op fixture; stored prescreen uses named FSM fixtures. Staging/current Moderation remain parent OPEN.']);
    }

    public function test_late_final_owner_response_expires_observation_and_post_response_revocation_has_the_adopted_boundary(): void
    {
        $pair = $this->identity('issue');
        $reads = 0;
        $late = true;
        $this->identityTransport(function () use (&$reads): void {
            $reads++;
            $this->assertSame(0, DB::transactionLevel());
        }, function () use (&$reads, &$late): void {
            if ($reads === 8) {
                if ($late) {
                    usleep(2_100_000);
                } else {
                    $this->identity('admin_loss');
                }
            }
        });
        $this->assertSame(503, $this->local($pair, CallContext::uuid())['status']);
        $this->assertSame(8, $reads);
        $late = false;
        $reads = 0;
        $s = CallContext::uuid();
        $this->assertSame(501, $this->local($pair, $s)['status'], 'Post-final-response revocation cannot retroactively change an already returned owner observation. No approval is enabled.');
        $this->assertSame(403, $this->send($pair, $s, true)['status']);
        $this->assertSame($this->before, $this->counts());
        $this->record('T14-late-response', ['late_response_ms' => 2100, 'expired_observation_denied' => true,
            'post_final_owner_response_revocation' => 'outside the adopted observation; next authorized status denies', 'no_approval_or_membership' => true]);
    }

    public function test_revocation_before_final_refresh_and_lock_delay_past_freshness_reject_without_http_under_locks(): void
    {
        $pair = $this->identity('issue');
        $this->filesTransport(function ($request, $response): void {
            if (str_ends_with($request->getUri()->getPath(), '/prepare') && $response->getStatusCode() === 200) {
                $this->identity('admin_loss');
            }
        });
        $s = CallContext::uuid();
        $this->assertSame(403, $this->local($pair, $s)['status']);
        $this->assertSame(403, $this->send($pair, $s, true)['status']);
        $this->identity('setup');
        $this->filesTransport();
        $http = 0;
        $this->identityTransport(function () use (&$http): void {
            $http++;
            $this->assertSame(0, DB::transactionLevel());
        });
        $delayed = false;
        DB::listen(function ($query) use (&$delayed, &$http): void {
            if ($http >= 8 && ! $delayed && str_contains($query->sql, '"gov_vetting_approval_intents"') && str_contains($query->sql, 'for update')) {
                $delayed = true;
                usleep(2_100_000);
            }
        });
        $this->assertSame(503, $this->local($pair, $s)['status']);
        $this->assertTrue($delayed);
        $this->assertSame(8, $http, 'No extra online refresh occurs under the delayed registry/intent locks.');
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($this->before, $this->counts());
        $this->record('T14', ['revoke_before_final_response_denied' => true, 'local_delay_ms' => 2100, 'rollback' => true,
            'remote_observation_boundary' => 'Revocation committed after the final owner response is not linearizably observable under Government SQL locks.']);
    }

    private function identityTransport(callable $before, ?callable $after = null): void
    {
        $stack = HandlerStack::create();
        $stack->push(fn ($next) => function ($request, $options) use ($next, $before, $after) {
            $before();

            return $next($request, $options)->then(function ($response) use ($after) {
                $after?->__invoke();

                return $response;
            });
        });
        $wire = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('government', 'identity', $this->identityUrl, $this->identityBearer, true), http: new Client(['handler' => $stack]));
        app()->instance(ReviewerPrincipalValidator::class, new ReviewerPrincipalValidator($wire));
        app()->instance(AccountReader::class, new HttpIdentityAccountReader($wire, fn ($purpose) => new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose])));
    }

    private function filesTransport(?callable $after = null, ?callable $before = null): void
    {
        $stack = HandlerStack::create();
        $stack->push(fn ($next) => function ($request, $options) use ($next, $before, $after) {
            $before?->__invoke($request);

            return $next($request, $options)->then(function ($response) use ($request, $after) {
                $after?->__invoke($request, $response);

                return $response;
            });
        });
        app()->instance(ReviewerPrepareClient::class, new ReviewerPrepareClient(new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('government', 'files', $this->filesUrl, $this->filesBearer, true), http: new Client(['handler' => $stack]))));
    }

    private function envelope(array $pair, string $s, bool $status = false, ?string $notes = null): array
    {
        return (new CallContext($status ? CallContext::uuid() : $s, CallContext::uuid(), ['type' => 'government', 'owner' => 'government',
            'id' => $this->v->ministry_id, 'purpose' => $status ? 'vetting.approval_status' : 'vetting.approve'], $pair['g'], expectedRevision: $status ? null : 0))
            ->envelope(['verification_id' => $this->v->id] + ($status ? ['approval_operation_id' => $s] : ['basis_verified' => true, 'review_notes' => $notes]), ! $status);
    }

    private function headers(array $pair): array
    {
        return ['Authorization' => 'Bearer '.$this->governmentBearer, 'X-Edufy-Files-Actor-Credential' => $pair['f']];
    }

    private function send(array $pair, string $s, bool $status = false, ?string $notes = null, array $change = []): array
    {
        $response = (new Client(['http_errors' => false]))->post($this->governmentUrl.'/internal/v1/vetting/'.($status ? 'approval-status' : 'approve'),
            ['headers' => $this->headers($pair), 'json' => array_replace_recursive($this->envelope($pair, $s, $status, $notes), $change)]);

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true)];
    }

    private function local(array $pair, string $s, bool $status = false): array
    {
        $request = Request::create('/internal/v1/vetting/'.($status ? 'approval-status' : 'approve'), 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($this->envelope($pair, $s, $status)));
        foreach ($this->headers($pair) as $key => $value) {
            $request->headers->set($key, $value);
        }
        $response = app(ReviewerAdmissionController::class)($request);

        return ['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)];
    }

    private function filesStatus(array $pair, string $p): array
    {
        $envelope = (new CallContext(CallContext::uuid(), CallContext::uuid(), ReviewerPrepareClient::scope($this->v->ministry_id), $pair['f']))
            ->envelope(['prepared_operation_id' => $p, 'target_type' => 'ministry_staff_verification', 'target_id' => $this->v->id], false);
        $response = (new Client(['http_errors' => false]))->post($this->filesUrl.'/internal/v1/attachments/status',
            ['headers' => ['Authorization' => 'Bearer '.$this->filesBearer], 'json' => $envelope]);

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true)];
    }

    private function identity(string $action, array $input = []): array
    {
        return $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/government-reviewer-admission.php',
            $input + ['account' => $this->reviewer, 'action' => $action]);
    }

    private function files(string $action, array $input = []): array
    {
        return $this->owners->run('files', 'modules/files/Files/tests/Fixtures/reviewer-prepare.php',
            $input + ['action' => $action, 'verification' => isset($this->v) ? $this->v->id : null]);
    }

    private function worker(string $service, string $script, array $input, array $extra): Process
    {
        $runtime = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true)[$service];
        $env = array_replace(getenv(), $extra, ['EDUFY_TEST_APP' => dirname(base_path()).'/'.$service, 'EDUFY_TEST_PROVIDERS' => '',
            'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'], 'DB_SCHEMA' => $service,
            'EDUFY_TEST_DB_OWNER' => $runtime['database_owner'], 'EDUFY_TEST_DATABASE' => 'guarded']);

        return new Process([PHP_BINARY, dirname(base_path(), 2).'/'.$script, json_encode($input, JSON_THROW_ON_ERROR)], dirname(base_path(), 2), $env, timeout: 30);
    }

    private function counts(): array
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), fn () => [
            'membership' => MinistryStaff::query()->count(), 'audit' => (new class extends Model {})->setTable('carrier_audit')->newQuery()->whereNull('carrier_audit.school_id')->count(),
            'outbox' => (new class extends Model {})->setTable('carrier_outbox')->newQuery()->where('origin_scope_type', 'platform')->whereNull('origin_scope_id')->count(),
            'government_results' => DB::table('gov_vetting_commands')->count(),
        ]);
    }

    private function record(string $name, array $data): void
    {
        $dir = dirname(base_path(), 2).'/storage/hybrid/f08c2-prepare-intent-status/runtime';
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($dir.'/'.getenv('TEST_RUN_ID').'-'.$name.'.json', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }

    private function env(string $key, string $value): void
    {
        $this->environment[$key] = getenv($key);
        putenv($key.'='.$value);
    }
}
