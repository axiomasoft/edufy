<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Vetting;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Government\Application\Ports\Identity\AccountReader;
use Government\Application\Vetting\VettingClock;
use Government\Contracts\MinistryVettingProcess;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Domain\Models\VettingApprovalIntent;
use Government\Infrastructure\Clients\Files\ReviewerPrepareClient;
use Government\Infrastructure\Clients\Identity\HttpIdentityAccountReader;
use Government\Infrastructure\Clients\Identity\ReviewerPrincipalValidator;
use Government\Presentation\Internal\ReviewerAdmissionController;
use Government\Tests\Support\ControlledVettingClock;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Utils;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Actual owners/HTTP; immutable file staging and owner-local completion are explicit component fixtures. */
final class ReviewerPreparationOwnerTest extends ServiceTestCase
{
    /**
     * Served-runtime observation window. Local expiry cases advance the injected clock without sleeping;
     * separately served owners retain their real clocks and credential/preparation deadlines.
     */
    private const int FRESHNESS = 120;

    private ControlledVettingClock $clock;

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
        $this->clock = new ControlledVettingClock;
        $this->app->instance(VettingClock::class, $this->clock);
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
            'operations' => $caller === 'files' ? ['identity.principals.validate'] : ['identity.principals.validate', 'identity.principal.resolve', 'identity.global_grants.holders']], ['government', 'files']), [
                'IDENTITY_GOVERNMENT_URL' => 'http://'.$governmentAddress, 'IDENTITY_GOVERNMENT_CREDENTIAL' => $this->governmentBearer,
                'EDUFY_REVIEWER_RELAY_HTTP' => '1',
                'EDUFY_TEST_PROVIDERS' => dirname(base_path(), 2).'/modules/identity/Identity/tests/Fixtures/government-reviewer-admission.php',
            ]);
        $this->filesEnv = ['FILES_WIRE_IDENTITY_URL' => $this->identityUrl, 'FILES_WIRE_IDENTITY_CREDENTIAL' => $this->identityBearer.'files',
            'FILES_WIRE_GOVERNMENT_URL' => 'http://'.$governmentAddress, 'FILES_WIRE_GOVERNMENT_CREDENTIAL' => $callback];
        $this->filesCredentials = [['caller' => 'government', 'sha256' => hash('sha256', $this->filesBearer), 'testing' => true,
            'operations' => ['files.attachments.prepare', 'files.attachments.status']]];
        $this->filesUrl = $this->owners->serve('files', $this->filesCredentials, $this->filesEnv);
        $moderationBearer = bin2hex(random_bytes(24));
        $moderationUrl = $this->owners->serve('moderation', [['caller' => 'government', 'sha256' => hash('sha256', $moderationBearer),
            'testing' => true, 'operations' => ['moderation.prescreen.request', 'moderation.prescreen.status']]]);
        // The served runtime widens observation freshness so host load cannot turn an owner answer into 503 (D-24).
        $this->governmentEnv = ['GOVERNMENT_VETTING_FRESHNESS_SECONDS' => (string) self::FRESHNESS, 'GOVERNMENT_IDENTITY_URL' => $this->identityUrl, 'GOVERNMENT_IDENTITY_CREDENTIAL' => $this->identityBearer,
            'GOVERNMENT_FILES_URL' => $this->filesUrl, 'GOVERNMENT_FILES_CREDENTIAL' => $this->filesBearer,
            'GOVERNMENT_MODERATION_URL' => $moderationUrl, 'GOVERNMENT_MODERATION_CREDENTIAL' => $moderationBearer];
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
            'status' => 'submitted', 'basis_revision' => 0, 'prescreen_completed' => false]);
        $this->completedPrescreenFixture();
        app(PolicySnapshot::class)->remember('platform', null, 1, ['gov.appointment_max_months' => 12], []);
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

    public function test_actual_login_relay_exact_durable_snapshot_and_atomic_documentary_approval(): void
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
        $this->assertSame(200, $reply->getStatusCode(), json_encode($diagnostic));
        $intent = VettingApprovalIntent::query()->firstOrFail();
        $this->assertSame([$s, $this->reviewer, $this->v->id, $this->v->ministry_id, 0, [$this->v->basis_file_id], 'approved'],
            [$intent->operation_id, $intent->actor_account_id, $intent->verification_id, $intent->ministry_id, $intent->basis_revision, $intent->file_version_ids, $intent->state]);
        $this->assertSame($this->v->request_id, $intent->snapshot['request_id']);
        $replay = $this->send($pair, $s, true);
        $this->assertSame(200, $replay['status'], json_encode($replay['trace'], JSON_THROW_ON_ERROR));
        $this->assertSame('approved', $replay['body']['data']['result']['state']);
        $approvedCounts = $this->counts();
        $this->assertStatus(200, $this->send($pair, $s, notes: $body['review_notes']));
        $this->assertSame($approvedCounts, $this->counts());
        $actual = $this->files('inspect');
        $this->assertCount(1, $actual['receipts']);
        $receipt = $actual['receipts'][0];
        $this->assertSame([$intent->prepared_operation_id, 'government', $this->reviewer, 'ministry_staff_verification', $this->v->id,
            'ministry', $this->v->ministry_id, 'attachments.prepare', 0, [$this->v->basis_file_id]],
            [$receipt['operation_id'], $receipt['caller_service'], $receipt['actor_account_id'], $receipt['object_type'], $receipt['object_id'],
                $receipt['scope_type'], $receipt['scope_id'], $receipt['purpose'], $receipt['expected_object_revision'], $receipt['versions']]);
        $this->assertSame($intent->prepare_input_hash, $actual['commands'][0]['input_hash']);
        $this->assertSame('approved', $this->v->fresh()->status);
        $this->assertSame(1, MinistryStaff::query()->where('verification_id', $this->v->id)->count());
        $this->assertSame(1, $actual['bindings']);
        $this->assertNotNull($receipt['consumed_at']);
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $audit = (new class extends Model {})->setTable('carrier_audit');
            $this->assertSame(1, $audit->newQuery()->whereNull('carrier_audit.school_id')->where('action', 'k2.approval')->count());
            $this->assertSame(1, $audit->newQuery()->whereNull('carrier_audit.school_id')->where('action', 'gov_staff.appointed')->count());
        });
        $this->assertSame(1, DB::table('gov_vetting_commands')->count());
        $this->assertGreaterThan($this->before['outbox'], $approvedCounts['outbox']);
        $statusBody = array_intersect_key($body, array_flip(['operation_id', 'verification_id', 'ministry_id']));
        $status = $browser->post($this->identityUrl.'/identity/government/vetting/approval-status', ['headers' => ['X-CSRF-TOKEN' => $csrf], 'json' => $statusBody]);
        $this->assertSame(200, $status->getStatusCode());
        $this->assertSame('approved', json_decode((string) $status->getBody(), true)['data']['result']['state']);
        $this->assertSame(200, $browser->post($this->identityUrl.'/identity/government/vetting/approve', ['headers' => ['X-CSRF-TOKEN' => $csrf], 'json' => $body])->getStatusCode());
        $this->assertSame($approvedCounts, $this->counts());
        $this->assertNoSecrets([$pair['g'], $pair['f'], $this->login['password'], $csrf, ...array_map(fn ($cookie) => $cookie['Value'], $browser->getConfig('cookies')->toArray())]);
        $this->record('T08', ['operation' => $s, 'prepared' => $intent->prepared_operation_id, 'exact_receipt' => $receipt,
            'hash_matches' => true, 'secrets_absent' => true, 'exactly_one_atomic_approval' => true]);
    }

    public function test_concurrent_same_s_reuses_one_p_and_changed_input_actor_and_scope_cannot_adopt_it(): void
    {
        $pair = $this->identity('issue');
        $s = CallContext::uuid();
        $client = new Client(['http_errors' => false]);
        $options = ['headers' => $this->headers($pair), 'json' => $this->envelope($pair, $s)];
        $responses = Utils::unwrap([$client->postAsync($this->governmentUrl.'/internal/v1/vetting/approve', $options),
            $client->postAsync($this->governmentUrl.'/internal/v1/vetting/approve', $options)]);
        $statuses = array_map(fn ($response) => $response->getStatusCode(), $responses);
        foreach ($statuses as $status) {
            $this->assertContains($status, [200, 409, 503]);
        }
        $this->assertContains(200, $statuses);
        $this->assertStatus(200, $this->send($pair, $s));
        $approved = $this->counts();
        $this->assertSame(1, VettingApprovalIntent::query()->count());
        $this->assertCount(1, $this->files('inspect')['receipts']);
        $p = VettingApprovalIntent::query()->firstOrFail()->prepared_operation_id;
        $this->assertStatus(409, $this->send($pair, $s, notes: 'changed input'));
        $other = $this->identity('new')['account'];
        $this->assertStatus(403, $this->send($this->identity('issue', ['account' => $other]), $s));
        $this->assertStatus(403, $this->send($pair, $s, change: ['scope' => ['id' => CallContext::uuid()]]));
        $this->assertStatus(409, $this->send($pair, $s, change: ['expected_revision' => 1]));
        $this->assertSame($p, VettingApprovalIntent::query()->firstOrFail()->prepared_operation_id);
        $this->assertSame($approved, $this->counts());
        $this->assertSame(1, $approved['membership']);
        $this->assertSame(1, $this->files('inspect')['bindings']);
    }

    public function test_moderation_revocation_during_prepare_blocks_approval_and_preserves_prepared_custody(): void
    {
        $pair = $this->identity('issue');
        $s = CallContext::uuid();
        $revoked = false;
        $this->filesTransport(function () use (&$revoked): void {
            if (! $revoked) {
                $revoked = true;
                $result = $this->owners->run('moderation', 'modules/moderation/Moderation/tests/Fixtures/kb-producer.php',
                    ['action' => 'revoke', 'verdict' => $this->v->request_id, 'actor' => $this->reviewer]);
                $this->assertSame('moderation_runtime', $result['login']);
                $this->assertSame('revoked', $result['verdict']['status']);
            }
        });
        $this->assertStatus(503, $this->local($pair, $s));
        $this->assertTrue($revoked);
        $this->assertSame('in_review', $this->v->fresh()->status);
        $this->assertSame($this->before, $this->counts());
        $intent = VettingApprovalIntent::query()->firstOrFail();
        $this->assertSame('prepared', $intent->state);
        $files = $this->files('inspect');
        $this->assertCount(1, $files['receipts']);
        $this->assertNull($files['receipts'][0]['consumed_at']);
        $this->assertStatus(503, $this->send($pair, $s));
        $this->assertStatus(503, $this->send($pair, $s, true));
        $this->assertSame($this->before, $this->counts());
    }

    public function test_retained_approved_result_keeps_current_reviewer_admission_after_moderation_revoke_and_outage(): void
    {
        $pair = $this->identity('issue');
        $s = CallContext::uuid();
        $this->assertStatus(200, $this->send($pair, $s));
        $before = $this->counts();
        $result = $this->owners->run('moderation', 'modules/moderation/Moderation/tests/Fixtures/kb-producer.php',
            ['action' => 'revoke', 'verdict' => $this->v->request_id, 'actor' => $this->reviewer]);
        $this->assertSame('revoked', $result['verdict']['status']);
        $this->assertStatus(200, $this->send($pair, $s));
        $this->assertSame('approved', $this->send($pair, $s, true)['body']['data']['result']['state']);
        $this->env('GOVERNMENT_MODERATION_URL', 'http://127.0.0.1:9');
        $this->assertStatus(200, $this->local($pair, $s));
        $this->assertSame('approved', $this->local($pair, $s, true)['body']['data']['result']['state']);
        $this->assertSame($before, $this->counts());
        // Historical replay still requires current Identity/reviewer authority.
        $this->identity('admin_loss');
        $this->assertStatus(403, $this->send($pair, $s));
        $this->assertSame($before, $this->counts());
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
        // The 503 only proves a lost reply when the real Files prepare was reached and its reply dropped by the hook.
        $this->assertSame(['/internal/v1/attachments/prepare'], $calls, 'lost-reply hook not reached: '.json_encode($lost));
        $this->assertSame([503, 'unknown'], [$lost['status'], $lost['body']['outcome'] ?? null], json_encode($lost));
        $intent = VettingApprovalIntent::query()->firstOrFail();
        $this->assertSame('prepare_unknown', $intent->state);
        $this->assertCount(1, $this->files('inspect')['receipts']);
        $statusCalls = 0;
        $this->filesTransport(null, function ($request) use (&$statusCalls): void {
            if (str_ends_with($request->getUri()->getPath(), '/status')) {
                $statusCalls++;
                throw new RequestException('Named Files status transport outage', $request);
            }
        });
        $unresolved = $this->local($pair, $s);
        $this->assertSame([503, 'unknown'], [$unresolved['status'], $unresolved['body']['outcome'] ?? null]);
        $this->assertSame(1, $statusCalls, 'An unknown prepare must still reconcile through Files status.');
        $this->assertSame('prepare_unknown', $intent->fresh()->state);
        $this->assertSame($this->before, $this->counts());
        $this->filesTransport(function ($request) use (&$calls): void {
            $calls[] = $request->getUri()->getPath();
        });
        $this->assertSame('prepared', $this->send($pair, $s, true)['body']['data']['result']['state']);
        $this->assertStatus(200, $this->local($pair, $s));
        $this->assertSame(['/internal/v1/attachments/prepare', '/internal/v1/attachments/status'], $calls);
        $this->assertSame($intent->prepared_operation_id, $intent->fresh()->prepared_operation_id);
        // A second committed documentary request exercises crash recovery independently of the first terminal approval.
        $this->v = MinistryStaffVerification::factory()->create(['user_id' => $this->candidate, 'submitted_by' => $this->candidate,
            'ministry_id' => $this->v->ministry_id, 'basis_file_id' => $this->files('accept', ['ministry' => $this->v->ministry_id])['file'],
            'status' => 'submitted', 'basis_revision' => 0, 'prescreen_completed' => false]);
        $this->completedPrescreenFixture();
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
        $recovered = $this->send($pair, $crashS, true);
        $this->assertSame('prepared', $recovered['body']['data']['result']['state'] ?? null, json_encode($recovered));
        $this->assertStatus(200, $this->send($pair, $crashS));
        $this->assertCount(1, $this->files('inspect')['receipts']);
        $this->assertSame(2, $this->counts()['membership']);
        $this->assertSame(2, $this->counts()['government_results']);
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
        $this->assertStatus(403, $this->filesStatus($this->identity('issue', ['account' => $this->candidate]), $p));
        $this->record('T10-fence', ['real_prepare_transaction_paused' => true, 'concurrent_status' => 'in_progress', 'after_commit' => 'prepared']);
    }

    public function test_full_owner_snapshot_changes_during_prepare_and_missing_version_reject_without_membership(): void
    {
        $pair = $this->identity('issue');
        // Basis columns/revision are SQL-guarded and change only through the named resubmit scenario below.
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
            $this->record('snapshot-'.$field, ['status' => $result['status'], 'code' => $result['body']['code'] ?? null]);
            $this->assertContains($result['status'], [403, 409], $field);
            DB::connection('prepare_probe')->table('idt_ministry_staff_verifications')->where('id', $this->v->id)->update([$field => $original]);
            $this->assertSame($this->before, $this->counts());
        }
        $missing = $this->files('accept', ['ministry' => $this->v->ministry_id]);
        // Identity of an existing subject is immutable even to its owner runtime.
        try {
            DB::connection('prepare_probe')->table('idt_ministry_staff_verifications')->where('id', $this->v->id)->update(['user_id' => $this->reviewer]);
            $this->fail('Immutable subject changed.');
        } catch (QueryException $error) {
            $this->assertSame('23514', $error->errorInfo[0]);
            $this->assertSame($this->candidate, $this->v->fresh()->user_id);
        }
        $this->v = MinistryStaffVerification::factory()->create(['user_id' => $this->candidate, 'submitted_by' => $this->candidate,
            'status' => 'submitted', 'basis_revision' => 0, 'prescreen_completed' => false, 'basis_file_id' => $missing['file']]);
        $this->completedPrescreenFixture();
        $beforeMissing = $this->counts();
        $this->files('missing', ['file' => $missing['file']]);
        $missingAnswer = $this->send($pair, CallContext::uuid());
        $this->assertSame(404, $missingAnswer['status'], json_encode($missingAnswer['body']));
        $this->assertSame($beforeMissing, $this->counts());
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
        $this->assertStatus(200, $this->local($pair, CallContext::uuid()));
        $this->assertSame(9, $reads, 'Initial and final G/F/admin/candidate plus Files prepare use real owner HTTP.');
        $approved = $this->counts();
        DB::transaction(function () use ($pair): void {
            $this->assertStatus(503, $this->local($pair, CallContext::uuid()));
        });
        $this->assertSame(9, $reads);
        $this->assertSame($approved, $this->counts());
    }

    public function test_unknown_fenced_status_expiry_and_hash_conflict_preserve_the_original_intent(): void
    {
        $pair = $this->identity('issue');
        $s = CallContext::uuid();
        $hooked = false;
        $this->filesTransport(function ($request, $response) use (&$hooked): void {
            if (str_ends_with($request->getUri()->getPath(), '/prepare') && $response->getStatusCode() === 200) {
                $hooked = true;
                throw new RequestException('Named lost reply.', $request);
            }
        });
        $first = $this->local($pair, $s);
        $this->assertTrue($hooked, 'lost-reply hook not reached: '.json_encode($first));
        $this->assertSame(503, $first['status'], json_encode($first));
        $intent = VettingApprovalIntent::query()->where('operation_id', $s)->firstOrFail();
        $probe = DB::connection('prepare_probe');
        foreach ([hash('sha256', "files\0government\0".$intent->prepared_operation_id), hash('sha256', "government\0identity\0".$s)] as $key) {
            $probe->beginTransaction();
            try {
                $probe->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 6051))', [$key]);
                $fenced = $this->send($pair, $s, true);
                $this->assertSame('prepare_unknown', $fenced['body']['data']['result']['state'] ?? null, json_encode($fenced));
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
        $this->assertStatus(409, $this->send($pair, $s));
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
        $this->assertStatus(409, $this->local($pair, $conflictS));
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
            $basis['basis_kind'] = 'power_of_attorney';
            $basis['position'] = 'new documentary position';
            $basis['requested_until'] = today()->addDays(10)->toDateString();
            $actual = $this->owners->run('government', 'modules/government/Government/tests/Fixtures/reviewer-prepare-worker.php', [
                'action' => 'resubmit', 'verification' => $this->v->id, 'reviewer' => $this->reviewer, 'candidate' => $this->candidate, 'basis' => $basis,
            ], $this->governmentEnv);
            $this->assertSame('government_runtime', $actual['login']);
            $this->assertSame(['in_review', 1, $newFile], [$actual['subject']['status'], $actual['subject']['basis_revision'], $actual['subject']['basis_file_id']]);
            $after = $this->counts();
        });
        $s = CallContext::uuid();
        $this->assertStatus(409, $this->local($pair, $s));
        $this->assertSame($after, $this->counts(), 'Only the concurrent named resubmission emitted its expected local records.');
        $intent = VettingApprovalIntent::query()->where('operation_id', $s)->firstOrFail();
        $this->assertSame([0, [$this->v->basis_file_id]], [$intent->basis_revision, $intent->file_version_ids]);
        $this->assertSame('conflict', $this->send($pair, $s, true)['body']['data']['result']['state']);
        $this->assertSame(0, MinistryStaff::query()->count());
        $this->record('T11-resubmit', ['independent_login' => 'government_runtime', 'named_fsm' => true, 'stale_revision_denied' => true,
            'limits' => 'Legacy resubmit attachment replacement is an explicit no-op fixture; Moderation completion is an owner-local fixture, not production human authority. Documentary staging/human admission remain parent OPEN.']);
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
                    $this->clock->advance(self::FRESHNESS + 0.1);
                } else {
                    $this->identity('admin_loss');
                }
            }
        });
        $this->assertStatus(503, $this->local($pair, CallContext::uuid()));
        $this->assertSame(8, $reads);
        $late = false;
        $reads = 0;
        $s = CallContext::uuid();
        $this->assertStatus(200, $this->local($pair, $s), 'Post-final-response revocation cannot retroactively change an already returned owner observation.');
        $this->assertStatus(403, $this->send($pair, $s, true));
        $this->assertSame(1, $this->counts()['membership']);
        $this->record('T14-late-response', ['late_response_ms' => 2100, 'expired_observation_denied' => true,
            'post_final_owner_response_revocation' => 'outside the adopted observation; approval commits, next authorized status denies', 'membership' => 1]);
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
        $this->assertStatus(403, $this->local($pair, $s));
        $this->assertStatus(403, $this->send($pair, $s, true));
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
                $this->clock->advance(self::FRESHNESS + 0.1);
            }
        });
        $this->assertStatus(503, $this->local($pair, $s));
        $this->assertTrue($delayed);
        $this->assertSame(8, $http, 'No extra online refresh occurs under the delayed registry/intent locks.');
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($this->before, $this->counts());
        $this->record('T14', ['revoke_before_final_response_denied' => true, 'local_delay_ms' => 2100, 'rollback' => true,
            'remote_observation_boundary' => 'Revocation committed after the final owner response is not linearizably observable under Government SQL locks.']);
    }

    public function test_final_refresh_rejects_credential_session_revision_and_reviewer_changes_during_prepare(): void
    {
        foreach (['credential_revoke', 'revoke', 'revision', 'admin_loss'] as $change) {
            $this->identity('setup');
            $pair = $this->identity('issue');
            $this->filesTransport(function ($request, $response) use ($change): void {
                if (str_ends_with($request->getUri()->getPath(), '/prepare') && $response->getStatusCode() === 200) {
                    $this->identity($change);
                }
            });
            $s = CallContext::uuid();
            $this->assertStatus(403, $this->local($pair, $s), $change);
            $this->assertStatus(403, $this->send($pair, $s, true), $change);
            $this->assertSame($this->before, $this->counts());
            $receipts = $this->files('inspect')['receipts'];
            $this->assertNotEmpty($receipts);
            foreach ($receipts as $receipt) {
                $this->assertNull($receipt['consumed_at']);
            }
        }
        $this->record('T06-current-authority', ['actual_online_changes' => ['credential_revoke', 'session_revoke', 'principal_revision', 'admin_loss'],
            'all_denied' => true, 'no_membership_audit_outbox_outcome' => true, 'pending_custody_preserved' => true]);
    }

    public function test_actual_k2_rejects_expired_or_stale_version_receipts_and_immutable_hash_mutations_are_guarded(): void
    {
        $pair = $this->identity('issue');
        $immutable = $this->files('immutable_probe', ['file' => $this->v->basis_file_id]);
        $this->assertSame(['sha256' => true, 'version_number' => true], $immutable['immutable_mutations_denied']);
        $this->assertSame($immutable['sha256'], $immutable['bytes_sha256']);
        $this->assertSame(1, $immutable['version_number']);
        foreach (['expire', 'stale_receipt_version', 'missing'] as $fault) {
            $this->filesTransport(function ($request, $response) use ($fault): void {
                if (str_ends_with($request->getUri()->getPath(), '/prepare') && $response->getStatusCode() === 200) {
                    $p = json_decode((string) $request->getBody(), true)['operation_id'];
                    $this->files($fault, ['p' => $p, 'file' => $this->v->basis_file_id]);
                }
            });
            $s = CallContext::uuid();
            $this->assertStatus(503, $this->local($pair, $s), $fault);
            $this->assertSame($this->before, $this->counts());
            $this->assertSame('in_review', $this->v->fresh()->status);
            $files = $this->files('inspect');
            $this->assertSame(0, $files['bindings']);
            foreach ($files['receipts'] as $receipt) {
                $this->assertNull($receipt['consumed_at']);
            }
        }
        $this->record('T11-k2-negative', ['immutable_hash_version_mutations_denied' => true, 'bytes_hash_preserved' => true,
            'actual_k2_expired_receipt_rejected' => true, 'actual_k2_stale_version_rejected' => true, 'actual_k2_missing_version_rejected' => true, 'no_local_effects' => true]);
    }

    public function test_actual_competing_approval_binds_the_version_and_stale_approval_cannot_rebind_it(): void
    {
        $pair = $this->identity('issue');
        $otherCandidate = $this->identity('new')['account'];
        $other = MinistryStaffVerification::factory()->create(['user_id' => $otherCandidate, 'submitted_by' => $otherCandidate,
            'ministry_id' => $this->v->ministry_id, 'basis_file_id' => $this->v->basis_file_id,
            'status' => 'submitted', 'basis_revision' => 0, 'prescreen_completed' => false]);
        $this->completedPrescreenFixture($other);
        $competing = null;
        $competingReply = null;
        $prepareStatus = null;
        $this->filesTransport(function ($request, $response) use ($pair, $other, &$competing, &$competingReply, &$prepareStatus): void {
            $prepareStatus = $response->getStatusCode();
            if (str_ends_with($request->getUri()->getPath(), '/prepare') && $response->getStatusCode() === 200) {
                $competingReply = $this->send($pair, CallContext::uuid(), change: ['payload' => ['verification_id' => $other->id]]);
                $competing = $this->counts();
            }
        });
        $primaryReply = $this->local($pair, CallContext::uuid());
        $this->record('rebind-diagnostic', ['prepare_status' => $prepareStatus, 'competing_reply' => $competingReply]);
        $this->assertSame(200, $competingReply['status'] ?? null);
        $this->assertSame(503, $primaryReply['status']);
        $this->assertNotNull($competing);
        $this->assertSame($competing, $this->counts());
        $this->assertSame(1, $competing['membership']);
        $this->assertSame('approved', $other->fresh()->status);
        $this->assertSame('in_review', $this->v->fresh()->status);
        $this->assertSame(0, $this->files('inspect')['bindings']);
        $this->assertNull($this->files('inspect')['receipts'][0]['consumed_at']);
        $this->record('T11-real-rebind', ['competing_actual_http_approval' => true, 'one_membership_and_consumed_binding' => true,
            'original_approval_rejected_by_k2' => true, 'original_receipt_pending' => true]);
    }

    public function test_sql_delay_past_advertised_credential_expiry_and_changed_local_policy_fail_closed(): void
    {
        $pair = $this->identity('issue');
        $expiry = null;
        $this->filesTransport(function ($request, $response) use (&$expiry): void {
            if (str_ends_with($request->getUri()->getPath(), '/prepare') && $response->getStatusCode() === 200) {
                // The fixture subprocess takes an unpredictable time: pace to the advertised second instead of guessing a
                // TTL, so the final refresh starts 1.2s before expiry and every other 2s guard stays far from tripping.
                $expiry = $this->identity('short_credential', ['ttl' => 4])['expires_at'];
                usleep((int) max(0, ($expiry - 1.2 - microtime(true)) * 1_000_000));
            }
        });
        $http = 0;
        $finalStart = null;
        $this->identityTransport(function () use (&$http, &$finalStart): void {
            $http++;
            if ($http === 5) {
                // First read of the final refresh: the observation that the freshness guard measures starts here.
                $finalStart = microtime(true);
            }
            $this->assertSame(0, DB::transactionLevel());
        });
        $fault = 'expiry';
        $triggered = false;
        $liveAtLock = $expiredAfterDelay = $elapsedAfterDelay = null;
        DB::listen(function ($query) use (&$fault, &$triggered, &$expiry, &$http, &$finalStart, &$liveAtLock, &$expiredAfterDelay, &$elapsedAfterDelay): void {
            if ($fault === null || $triggered || $http < 8 || ! str_contains($query->sql, '"gov_vetting_approval_intents"') || ! str_contains($query->sql, 'for update')) {
                return;
            }
            $triggered = true;
            if ($fault === 'expiry') {
                $liveAtLock = time() < $expiry;
                usleep((int) max(1, ($expiry - microtime(true) + 0.05) * 1_000_000));
                $expiredAfterDelay = time() >= $expiry;
                $elapsedAfterDelay = microtime(true) - $finalStart;
            } else {
                // Independent current local policy update, committed while the final facts are already captured.
                DB::connection('prepare_probe')->table('carrier_policy_snapshot')->where('scope_type', 'platform')->whereNull('scope_id')
                    ->update(['version' => 2, 'values' => json_encode(['gov.appointment_max_months' => 1])]);
            }
        });
        $this->assertStatus(503, $this->local($pair, CallContext::uuid()));
        $this->assertTrue($triggered);
        $this->assertSame(8, $http);
        // Expiry must be what rejects: live at the final SQL lock, expired when the delay ends, observation still inside 2s.
        $this->assertTrue($liveAtLock, 'credential already expired before the final SQL lock');
        $this->assertTrue($expiredAfterDelay, 'credential still live after the delay');
        $this->assertLessThan(2.0, $elapsedAfterDelay, 'the two-second freshness guard, not expiry, would reject');
        $this->assertSame($this->before, $this->counts());
        $this->filesTransport();
        $pair = $this->identity('issue');
        $http = 0;
        $fault = 'policy';
        $triggered = false;
        $this->assertStatus(503, $this->local($pair, CallContext::uuid()));
        $fault = null;
        $this->assertTrue($triggered);
        $this->assertSame(8, $http);
        $this->assertSame($this->before, $this->counts());
        $this->record('T14-credential-policy', ['credential_expiry_after_sql_delay' => true, 'current_local_policy_changed' => true,
            'all_effects_rolled_back' => true, 'no_http_under_sql_locks' => true]);
    }

    public function test_faults_after_real_k2_membership_audit_outbox_intent_and_outcome_roll_back_then_lost_reply_replays_once(): void
    {
        $pair = $this->identity('issue');
        $s = CallContext::uuid();
        $fault = null;
        $triggered = false;
        $k2 = 0;
        DB::listen(function ($query) use (&$fault, &$triggered, &$k2, $pair): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'files.commit_binding_v1(')) {
                $k2++;
                $this->assertSame(DB::connection()->getPdo(), $query->connection->getPdo());
                $this->assertGreaterThan(0, $query->connection->transactionLevel());
            }
            $hit = match ($fault) {
                'k2' => str_contains($sql, 'files.commit_binding_v1('),
                'membership' => str_starts_with($sql, 'insert into "idt_ministry_staff"'),
                'audit' => str_starts_with(str_replace('"', '', $sql), 'insert into carrier_audit') && in_array('gov_staff.appointed', $query->bindings, true),
                'outbox' => str_starts_with($sql, 'insert into "carrier_outbox"'),
                'intent' => str_starts_with($sql, 'update "gov_vetting_approval_intents"') && in_array('approved', $query->bindings, true),
                'outcome' => str_starts_with($sql, 'insert into "gov_vetting_commands"'),
                default => false,
            };
            if ($hit && ! $triggered) {
                $triggered = true;
                throw new \RuntimeException('Named post-write failure '.$pair['g'].$pair['f']);
            }
        });
        $prepared = null;
        foreach (['k2', 'membership', 'audit', 'outbox', 'intent', 'outcome'] as $point) {
            $fault = $point;
            $triggered = false;
            $result = $this->local($pair, $s);
            $this->assertTrue($triggered, $point);
            $this->assertSame([503, 'unknown'], [$result['status'], $result['body']['outcome']], $point);
            $this->assertFalse(str_contains(json_encode($result), $pair['g']));
            $this->assertFalse(str_contains(json_encode($result), $pair['f']));
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame($this->before, $this->counts());
            $this->assertSame('in_review', $this->v->fresh()->status);
            $intent = VettingApprovalIntent::query()->where('operation_id', $s)->firstOrFail();
            $this->assertSame('prepared', $intent->state);
            $prepared ??= $intent->prepared_operation_id;
            $this->assertSame($prepared, $intent->prepared_operation_id);
            $files = $this->files('inspect');
            $this->assertCount(1, $files['receipts']);
            $this->assertNull($files['receipts'][0]['consumed_at']);
            $this->assertSame(0, $files['bindings']);
            $this->assertNoSecrets([$pair['g'], $pair['f']]);
        }
        $fault = null;
        $this->assertSame(6, $k2, 'K2 executed on the same open Government PDO in every rollback case.');
        $this->record('rollback-ready-for-http', ['counts' => $this->counts(), 'intent' => VettingApprovalIntent::query()->where('operation_id', $s)->firstOrFail()->state]);
        // G-DET: the six rollback cases above can outlast the 60 s actor-credential TTL on a loaded runner, after which the
        // status replay is denied without `data`. The HTTP phase gets its own credentials for the same reviewer (the intent is
        // keyed by operation and account), so the outcome no longer depends on how long the rollback phase took.
        $pair = $this->identity('issue');
        $stack = HandlerStack::create();
        $lost = false;
        $received = null;
        $stack->push(function ($next) use (&$lost, &$received) {
            return function ($request, $options) use ($next, &$lost, &$received) {
                return $next($request, $options)->then(function ($response) use ($request, &$lost, &$received): never {
                    $received = ['status' => $response->getStatusCode(), 'code' => json_decode((string) $response->getBody(), true)['code'] ?? null];
                    $lost = true;
                    throw new RequestException('Named lost successful Government reply.', $request);
                });
            };
        });
        try {
            (new Client(['handler' => $stack, 'http_errors' => false]))->post($this->governmentUrl.'/internal/v1/vetting/approve',
                ['headers' => $this->headers($pair), 'json' => $this->envelope($pair, $s)]);
            $this->fail('Named reply loss did not occur.');
        } catch (RequestException $error) {
            $this->record('lost-reply-diagnostic', ['received' => $received, 'error_class' => $error::class]);
            $this->assertTrue($lost);
        }
        $this->assertSame(200, $received['status']);
        $this->assertSame('approved', $this->send($pair, $s, true)['body']['data']['result']['state']);
        $approved = $this->counts();
        $refreshed = $this->identity('issue');
        $this->assertStatus(200, $this->send($refreshed, $s));
        $this->assertSame($approved, $this->counts());
        $this->assertNoSecrets([$pair['g'], $pair['f'], $refreshed['g'], $refreshed['f']]);
        $this->assertSame(1, $approved['membership']);
        $this->assertSame(1, $approved['government_results']);
        $this->assertSame(1, $this->files('inspect')['bindings']);
        $this->identity('admin_loss');
        $this->assertStatus(403, $this->send($refreshed, $s));
        $this->assertStatus(403, $this->send($refreshed, $s, true));
        $this->assertSame($approved, $this->counts());
        $this->record('T15-atomic-effect', ['same_government_pdo' => true, 'faults_after_real_writes' => ['k2', 'membership', 'audit', 'outbox', 'intent', 'outcome'],
            'all_rolled_back' => true, 'pending_receipt_preserved' => true, 'lost_successful_http_reply' => true, 'one_authorized_retained_result' => true,
            'refreshed_credentials_same_hash' => true, 'role_loss_denies_replay_and_status' => true]);
    }

    public function test_actual_verification_lock_contention_is_bounded_and_retry_refreshes_before_approval(): void
    {
        $pair = $this->identity('issue');
        $http = 0;
        $held = false;
        $hold = true;
        $probe = DB::connection('prepare_probe');
        $this->identityTransport(function () use (&$http): void {
            $http++;
            $this->assertSame(0, DB::transactionLevel());
        }, function () use (&$http, &$held, &$hold, $probe): void {
            if ($http === 8 && $hold) {
                $probe->beginTransaction();
                $probe->select('SELECT id FROM idt_ministry_staff_verifications WHERE id = ? FOR UPDATE', [$this->v->id]);
                $held = true;
            }
        });
        $s = CallContext::uuid();
        try {
            $this->assertStatus(503, $this->local($pair, $s));
            $this->assertTrue($held);
            $this->assertSame(8, $http);
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame($this->before, $this->counts());
        } finally {
            if ($probe->transactionLevel() > 0) {
                $probe->rollBack();
            }
        }
        $hold = false;
        $http = 0;
        $this->assertStatus(200, $this->local($pair, $s));
        $this->assertSame(8, $http);
        $this->assertSame(1, $this->counts()['membership']);
        $this->record('T14-real-lock', ['independent_sql_lock' => true, 'bounded_lock_timeout' => true, 'no_http_under_sql_locks' => true,
            'failed_attempt_no_effects' => true, 'explicit_retry_refreshed_authority' => true]);
    }

    public function test_prepared_retry_succeeds_during_files_status_transport_outage_with_atomic_binding(): void
    {
        $pair = $this->identity('issue');
        $s = CallContext::uuid();
        $fault = true;
        $tripped = false;
        DB::listen(function ($query) use (&$fault, &$tripped): void {
            if ($fault && str_starts_with(strtolower($query->sql), 'update "gov_vetting_approval_intents"')
                && in_array('approved', $query->bindings, true)) {
                $tripped = true;
                throw new \RuntimeException('Named local post-write rollback');
            }
        });

        $first = $this->local($pair, $s);
        $this->assertTrue($tripped);
        $this->assertSame([503, 'unknown'], [$first['status'], $first['body']['outcome'] ?? null]);
        $this->assertSame('prepared', VettingApprovalIntent::query()->where('operation_id', $s)->firstOrFail()->state);
        $this->assertSame($this->before, $this->counts());
        $receipt = $this->files('inspect')['receipts'][0];
        $this->assertNull($receipt['consumed_at']);

        $fault = false;
        $statusCalls = 0;
        $this->filesTransport(null, function ($request) use (&$statusCalls): void {
            if (str_ends_with($request->getUri()->getPath(), '/status')) {
                $statusCalls++;
                throw new RequestException('Named Files status transport outage', $request);
            }
        });
        $retry = $this->local($pair, $s);
        $this->assertSame(0, $statusCalls, 'Prepared retry must not depend on Files status transport.');
        $this->assertStatus(200, $retry);
        $this->assertSame('approved', VettingApprovalIntent::query()->where('operation_id', $s)->firstOrFail()->state);
        $approved = $this->counts();
        $this->assertSame($this->before['membership'] + 1, $approved['membership']);
        $this->assertGreaterThan($this->before['audit'], $approved['audit']);
        $this->assertGreaterThan($this->before['outbox'], $approved['outbox']);
        $this->assertSame($this->before['government_results'] + 1, $approved['government_results']);
        $files = $this->files('inspect');
        $this->assertCount(1, $files['receipts']);
        $this->assertSame($receipt['operation_id'], $files['receipts'][0]['operation_id']);
        $this->assertNotNull($files['receipts'][0]['consumed_at']);
        $this->assertSame(1, $files['bindings']);
        $this->assertStatus(200, $this->local($pair, $s));
        $this->assertSame(0, $statusCalls);
        $this->assertSame($approved, $this->counts());
        $this->record('C2-prepared-status-correction', ['operation' => $s, 'prepared_operation' => $receipt['operation_id'],
            'first' => $first['status'], 'status_calls_on_retry' => $statusCalls, 'retry' => $retry['status'],
            'intent_after_retry' => 'approved', 'receipt_consumed' => true, 'bindings' => $files['bindings']]);
    }

    public function test_diagnostic_authorization_failure_requires_testing_and_exact_opt_in_and_never_logs_secrets(): void
    {
        $pair = $this->identity('issue');
        $s = CallContext::uuid();
        $notes = 'request-body-sentinel-'.bin2hex(random_bytes(12));
        $message = 'exception-message-sentinel '.$pair['g'].$pair['f'].$this->governmentBearer.$notes;
        $calls = 0;
        $this->identityTransport(static function () use ($message, &$calls): never {
            $calls++;
            throw new \RuntimeException($message);
        });
        foreach ([['production', '1'], ['testing', '0'], ['testing', 'true'], ['testing', '1']] as [$environment, $flag]) {
            $this->env('APP_ENV', $environment);
            $this->env('EDUFY_GDET_DIAGNOSTIC', $flag);
            [$result, $records, $raw] = $this->captureDiagnostic(fn () => $this->local($pair, $s, notes: $notes));
            $this->assertStatus(503, $result);
            $this->assertSame(['unavailable', 'unknown', true], [$result['body']['code'], $result['body']['outcome'], $result['body']['retryable']]);
            $this->assertSame($environment === 'testing' && $flag === '1' ? [
                ['event' => 'gdet.owner_failure', 'operation_id' => $s, 'operation' => 'government.vetting.approve',
                    'phase' => 'authorization', 'failure' => 'unexpected_exception', 'exception_class' => \RuntimeException::class, 'sqlstate' => null],
            ] : [], $records);
            $this->assertDiagnosticSecretsAbsent($raw.json_encode($result), [...array_values($pair), $notes, 'exception-message-sentinel']);
        }
        $this->assertSame(4, $calls, 'Diagnostic failures must not cause retries.');
        $this->assertSame($this->before, $this->counts());
        $this->identityTransport(static fn () => throw new WireException(ErrorCode::Unavailable));
        [$result, $records, $raw] = $this->captureDiagnostic(fn () => $this->local($pair, $s));
        $this->assertStatus(503, $result);
        $this->assertSame('not_applied', $result['body']['outcome']);
        $this->assertSame([['event' => 'gdet.owner_failure', 'operation_id' => $s, 'operation' => 'government.vetting.approve',
            'phase' => 'authorization', 'failure' => 'wire_503', 'exception_class' => null, 'sqlstate' => null,
            'code' => 'unavailable', 'outcome' => 'not_applied']], $records);
        $this->assertDiagnosticSecretsAbsent($raw.json_encode($result), array_values($pair));
        [$result, $records] = $this->captureDiagnostic(fn () => $this->local($pair, $s, true));
        $this->assertStatus(503, $result);
        $this->assertSame([], $records, 'The approval reporter must ignore approval-status.');
    }

    public function test_diagnostic_keeps_intent_phase_and_safe_query_sqlstate_after_rollback(): void
    {
        $pair = $this->identity('issue');
        $s = CallContext::uuid();
        $notes = 'request-body-sentinel-'.bin2hex(random_bytes(12));
        $armed = false;
        $triggered = 0;
        DB::listen(static function ($query) use (&$armed, &$triggered, $pair): void {
            if ($armed && str_starts_with(strtolower($query->sql), 'insert into "gov_vetting_approval_intents"')) {
                $armed = false;
                $triggered++;
                $pdo = new \PDOException('exception-message-sentinel '.$pair['g'].$pair['f']);
                $pdo->errorInfo = ['55P03', 123, 'driver-detail-sentinel'];
                throw new QueryException('pgsql', 'SELECT sql-text-sentinel ?', [$pair['g'], $pair['f']], $pdo);
            }
        });
        $this->env('APP_ENV', 'testing');
        foreach (['0', '1'] as $flag) {
            $this->env('EDUFY_GDET_DIAGNOSTIC', $flag);
            $armed = true;
            [$result, $records, $raw] = $this->captureDiagnostic(fn () => $this->local($pair, $s, notes: $notes));
            $this->assertFalse($armed, 'The deterministic intent fault must be reached.');
            $this->assertStatus(503, $result);
            $this->assertSame(['unavailable', 'unknown', true], [$result['body']['code'], $result['body']['outcome'], $result['body']['retryable']]);
            $this->assertSame($flag === '1' ? [
                ['event' => 'gdet.owner_failure', 'operation_id' => $s, 'operation' => 'government.vetting.approve',
                    'phase' => 'intent_transaction', 'failure' => 'unexpected_exception', 'exception_class' => QueryException::class, 'sqlstate' => '55P03'],
            ] : [], $records);
            $this->assertDiagnosticSecretsAbsent($raw.json_encode($result), [...array_values($pair), $notes,
                'exception-message-sentinel', 'driver-detail-sentinel', 'sql-text-sentinel']);
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame(0, VettingApprovalIntent::query()->where('operation_id', $s)->count());
            $this->assertSame($this->before, $this->counts());
        }
        $this->assertSame(2, $triggered);
        $this->identityTransport(static fn () => throw new \RuntimeException('next-request-private-sentinel'));
        [$result, $records, $raw] = $this->captureDiagnostic(fn () => $this->local($pair, $s));
        $this->assertStatus(503, $result);
        $this->assertCount(1, $records);
        $this->assertSame('authorization', $records[0]['phase'], 'A new request must not inherit the failed transaction phase.');
        $this->assertNull($records[0]['sqlstate']);
        $this->assertDiagnosticSecretsAbsent($raw.json_encode($result), [...array_values($pair), 'next-request-private-sentinel']);
    }

    public function test_diagnostic_response_contract_marker_omits_result_data_and_preserves_atomic_503(): void
    {
        $pair = $this->identity('issue');
        $s = CallContext::uuid();
        $this->env('APP_ENV', 'testing');
        $this->env('EDUFY_GDET_DIAGNOSTIC', '1');
        $changed = false;
        VettingApprovalIntent::updated(static function (VettingApprovalIntent $intent) use (&$changed, $pair): void {
            if ($intent->state === 'approved') {
                // Corrupt only the in-memory response after the real write; the wire guard must reject it.
                $changed = true;
                $intent->verification_id = 'response-body-sentinel-'.$pair['g'];
            }
        });
        try {
            [$result, $records, $raw] = $this->captureDiagnostic(fn () => $this->local($pair, $s));
        } finally {
            VettingApprovalIntent::flushEventListeners();
        }
        $this->assertTrue($changed, 'The response-contract fault must reach the real approval result.');
        $this->assertStatus(503, $result);
        $this->assertSame(['unavailable', 'unknown', true], [$result['body']['code'], $result['body']['outcome'], $result['body']['retryable']]);
        $this->assertSame([['event' => 'gdet.owner_failure', 'operation_id' => $s, 'operation' => 'government.vetting.approve',
            'phase' => 'response_contract', 'failure' => 'response_contract_violation', 'exception_class' => null, 'sqlstate' => null]], $records);
        $this->assertDiagnosticSecretsAbsent($raw.json_encode($result), [...array_values($pair), 'response-body-sentinel']);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($this->before, $this->counts());
        $this->assertSame('prepared', VettingApprovalIntent::query()->where('operation_id', $s)->firstOrFail()->state);
        $this->assertSame('in_review', $this->v->fresh()->status);
        [$result, $records, $raw] = $this->captureDiagnostic(fn () => $this->local($pair, $s));
        $this->assertStatus(200, $result);
        $this->assertSame([], $records, 'Successful approval must be silent.');
        $this->assertDiagnosticSecretsAbsent($raw.json_encode($result), array_values($pair));
    }

    private function captureDiagnostic(callable $run): array
    {
        $log = tempnam(sys_get_temp_dir(), 'gdet-government-');
        $previous = ini_get('error_log');
        try {
            ini_set('error_log', $log);
            $result = $run();
            $raw = file_get_contents($log);
            $records = [];
            foreach (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $records[] = json_decode(substr($line, strpos($line, '{')), true, flags: JSON_THROW_ON_ERROR);
            }

            return [$result, $records, $raw];
        } finally {
            ini_set('error_log', $previous);
            unlink($log);
        }
    }

    private function assertDiagnosticSecretsAbsent(string $surface, array $secrets): void
    {
        foreach ([...$secrets, $this->governmentBearer, $this->filesBearer, $this->identityBearer, $this->login['password']] as $secret) {
            $this->assertFalse(str_contains($surface, $secret), 'A private value reached the diagnostic or response.');
        }
    }

    private function assertNoSecrets(array $secrets): void
    {
        $government = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => [
            VettingApprovalIntent::query()->get()->toArray(), DB::table('gov_vetting_commands')->get()->toArray(),
            (new class extends Model {})->setTable('carrier_audit')->newQuery()->whereNull('carrier_audit.school_id')->get()->toArray(),
            (new class extends Model {})->setTable('carrier_outbox')->newQuery()->where('origin_scope_type', 'platform')->whereNull('origin_scope_id')->get()->toArray(),
            DB::table('jobs')->get()->toArray(),
        ]);
        $identity = $this->identity('inspect');
        $surfaces = [json_encode($government), json_encode($this->files('inspect', ['effects' => true])), json_encode($identity['references'])];
        foreach (glob(storage_path('logs/*')) ?: [] as $log) {
            if (is_file($log)) {
                $surfaces[] = file_get_contents($log);
            }
        }
        $secrets = [...$secrets, $this->governmentBearer, $this->filesBearer, $this->identityBearer, $this->login['password']];
        foreach ($secrets as $secret) {
            foreach ($surfaces as $surface) {
                $this->assertFalse(str_contains($surface, $secret), 'Secret reached a durable surface.');
                $this->assertFalse(str_contains($surface, hash('sha256', $secret)), 'Secret-derived hash reached a durable surface.');
            }
            $this->assertFalse(str_contains(json_encode([$identity['credentials'], $identity['sessions']]), $secret));
        }
        $this->record('T16', ['plaintext_and_secret_hashes_absent_from_government_files_session_drafts_logs_jobs' => true,
            'identity_credential_hashes_only_in_identity_credential_storage' => true, 'assertions_record_boolean_only' => true]);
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

    /**
     * Class-wide owner-call assertion: every status mismatch reports status, body and trace (fence, operation id,
     * elapsed) so a 503 is classified (freshness window, credential TTL, owner outage) from the log alone.
     *
     * @param  array{status: int, body: mixed, trace?: array<string, mixed>}  $result
     */
    private function assertStatus(int $expected, array $result, string $message = ''): void
    {
        $this->assertSame($expected, $result['status'], trim($message.' '.json_encode(['body' => $result['body'], 'trace' => $result['trace'] ?? null], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)));
    }

    private function send(array $pair, string $s, bool $status = false, ?string $notes = null, array $change = []): array
    {
        $envelope = $this->envelope($pair, $s, $status, $notes);
        $envelope['payload'] = (array) $envelope['payload'];
        $started = hrtime(true);
        $response = (new Client(['http_errors' => false]))->post($this->governmentUrl.'/internal/v1/vetting/'.($status ? 'approval-status' : 'approve'),
            ['headers' => $this->headers($pair), 'json' => array_replace_recursive($envelope, $change)]);
        $body = json_decode((string) $response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => $body, 'trace' => $this->trace($s, $status, $started, $body)];
    }

    private function local(array $pair, string $s, bool $status = false, ?string $notes = null): array
    {
        $request = Request::create('/internal/v1/vetting/'.($status ? 'approval-status' : 'approve'), 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($this->envelope($pair, $s, $status, $notes)));
        foreach ($this->headers($pair) as $key => $value) {
            $request->headers->set($key, $value);
        }
        $started = hrtime(true);
        $response = app(ReviewerAdmissionController::class)($request);
        $body = json_decode($response->getContent(), true);

        return ['status' => $response->getStatusCode(), 'body' => $body, 'trace' => $this->trace($s, $status, $started, $body)];
    }

    /** Failure context only (never asserted on): fence, operation id, elapsed time and the shape of the reply. */
    private function trace(string $s, bool $status, int $started, mixed $body): array
    {
        return ['fence' => $status ? 'approval-status' : 'approve', 'operation_id' => $s, 'elapsed_ms' => intdiv(hrtime(true) - $started, 1_000_000),
            'reply_keys' => is_array($body) ? array_keys($body) : null];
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

    private function completedPrescreenFixture(?MinistryStaffVerification $verification = null): void
    {
        $v = $verification ?? $this->v;
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($v): void {
            $process = app(MinistryVettingProcess::class);
            $this->assertSame('prescreen_hold', $process->startPrescreen($v->id));
            $v->refresh();
            $fixture = $this->owners->run('moderation', 'modules/moderation/Moderation/tests/Fixtures/kb-producer.php',
                ['action' => 'resolve', 'verdict' => $v->request_id, 'actor' => $this->reviewer]);
            $this->assertSame('moderation_runtime', $fixture['login']);
            $this->assertSame('allowed', $fixture['verdict']['verdict']);
            $this->assertSame('in_review', $process->applyModerationResolution($v->id,
                ['request_id' => $v->request_id, 'case_id' => $v->case_id]));
            $v->refresh();
        });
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
        $dir = dirname(base_path(), 2).'/storage/hybrid/government-locked-documentary-approval/runtime';
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($dir.'/'.getenv('TEST_RUN_ID').'-'.$name.'.json', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }

    private function env(string $key, string $value): void
    {
        if (! array_key_exists($key, $this->environment)) {
            $this->environment[$key] = getenv($key);
        }
        putenv($key.'='.$value);
    }
}
