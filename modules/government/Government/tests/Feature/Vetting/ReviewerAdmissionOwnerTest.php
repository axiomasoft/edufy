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
use Edufy\Wire\Server\CallerIdentity;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Government\Application\Ports\Identity\AccountReader;
use Government\Application\Vetting\ReviewerActorContext;
use Government\Application\Vetting\ReviewerAdmission;
use Government\Contracts\MinistryVettingProcess;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Infrastructure\Clients\Identity\HttpIdentityAccountReader;
use Government\Infrastructure\Clients\Identity\ReviewerPrincipalValidator;
use Government\Presentation\Internal\ReviewerAdmissionController;
use Government\Presentation\Internal\ReviewerAdmissionHandlers;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Utils;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Admission prefix only. Real Identity/Government processes; no Files app or accepting principal double. */
final class ReviewerAdmissionOwnerTest extends ServiceTestCase
{
    private ?OwnerApplications $owners = null;

    private array $environment = [];

    private string $reviewer;

    private string $candidate;

    private MinistryStaffVerification $verification;

    private string $serviceBearer;

    private string $identityBearer;

    private string $identityUrl;

    private string $governmentUrl;

    private array $login;

    private array $sentinels = [];

    private array $before;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->assertSame('government_runtime', DB::selectOne('SELECT session_user AS login')->login);
        [$this->reviewer, $this->candidate] = json_decode(getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        // File version is an admission fixture; actual Moderation completion below is owner-local only.
        $this->verification = MinistryStaffVerification::factory()->create(['user_id' => $this->candidate,
            'submitted_by' => $this->candidate, 'basis_file_id' => CallContext::uuid(), 'status' => 'submitted',
            'basis_revision' => 0, 'prescreen_completed' => false]);
        $this->owners = new OwnerApplications;
        $runtimes = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR);
        $runtimes['government'] = ['username' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'password' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'database_owner' => getenv('DB_USERNAME')];
        $this->env('EDUFY_TEST_RUNTIME_APPS', json_encode($runtimes, JSON_THROW_ON_ERROR));
        $this->serviceBearer = bin2hex(random_bytes(24));
        $this->identityBearer = bin2hex(random_bytes(24));
        $governmentAddress = OwnerApplications::address();
        $this->identityUrl = $this->owners->serve('identity', [['caller' => 'government', 'sha256' => hash('sha256', $this->identityBearer),
            'testing' => true, 'operations' => ['identity.principals.validate', 'identity.account_reader.is_platform_administrator', 'identity.account_reader.exists',
                'identity.platform_administrator_directory.administrator_ids']]], [
                    'IDENTITY_GOVERNMENT_URL' => 'http://'.$governmentAddress, 'IDENTITY_GOVERNMENT_CREDENTIAL' => $this->serviceBearer,
                    'EDUFY_REVIEWER_RELAY_HTTP' => '1',
                    'EDUFY_TEST_PROVIDERS' => dirname(base_path(), 2).'/modules/identity/Identity/tests/Fixtures/government-reviewer-admission.php',
                ]);
        $credentials = [];
        foreach (['identity', 'school'] as $caller) {
            $credentials[] = ['caller' => $caller, 'sha256' => hash('sha256', $caller === 'identity' ? $this->serviceBearer : str_repeat('n', 48)),
                'testing' => true, 'operations' => ['government.vetting.approve', 'government.vetting.approval_status']];
        }
        $moderationBearer = bin2hex(random_bytes(24));
        $moderationUrl = $this->owners->serve('moderation', [['caller' => 'government', 'sha256' => hash('sha256', $moderationBearer),
            'testing' => true, 'operations' => ['moderation.prescreen.request', 'moderation.prescreen.status']]]);
        $this->governmentUrl = $this->owners->serve('government', $credentials, [
            'GOVERNMENT_IDENTITY_URL' => $this->identityUrl, 'GOVERNMENT_IDENTITY_CREDENTIAL' => $this->identityBearer,
            'GOVERNMENT_FILES_URL' => 'http://files-must-never-be-contacted.invalid',
            'GOVERNMENT_MODERATION_URL' => $moderationUrl, 'GOVERNMENT_MODERATION_CREDENTIAL' => $moderationBearer,
        ], $governmentAddress);
        config()->set('government.wire.credentials', $credentials);
        $this->env('GOVERNMENT_IDENTITY_URL', $this->identityUrl);
        $this->env('GOVERNMENT_IDENTITY_CREDENTIAL', $this->identityBearer);
        $this->env('GOVERNMENT_MODERATION_URL', $moderationUrl);
        $this->env('GOVERNMENT_MODERATION_CREDENTIAL', $moderationBearer);
        $this->login = $this->fixture('setup');
        $this->assertSame('identity_runtime', $this->login['login']);
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $process = app(MinistryVettingProcess::class);
            $this->assertSame('prescreen_hold', $process->startPrescreen($this->verification->id));
            $this->verification->refresh();
            $result = $this->owners->run('moderation', 'modules/moderation/Moderation/tests/Fixtures/kb-producer.php',
                ['action' => 'resolve', 'verdict' => $this->verification->request_id, 'actor' => $this->reviewer]);
            $this->assertSame('moderation_runtime', $result['login']);
            $this->assertSame('in_review', $process->applyModerationResolution($this->verification->id,
                ['request_id' => $this->verification->request_id, 'case_id' => $this->verification->case_id]));
            $this->verification->refresh();
        });
        $this->before = $this->counts();
        $this->sentinels = [$this->serviceBearer, $this->identityBearer, $this->login['password']];
        $this->assertFalse(class_exists('Identity\\Domain\\Models\\User'));
    }

    protected function tearDown(): void
    {
        $this->owners?->stop();
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key.'='.$value);
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_actual_http_csrf_password_login_relay_keeps_unknown_custody_when_files_is_unavailable(): void
    {
        $client = new Client(['http_errors' => false, 'cookies' => new CookieJar]);
        $csrf = json_decode((string) $client->get($this->identityUrl.'/identity/csrf')->getBody(), true)['csrf_token'];
        $this->sentinels[] = $csrf;
        $exchange = (new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.exchange']))->envelope(['audience' => 'government'], false);
        $this->assertSame(401, $client->post($this->identityUrl.'/internal/v1/principals/exchange', ['headers' => ['X-CSRF-TOKEN' => $csrf], 'json' => $exchange])->getStatusCode());
        $this->assertSame(403, $client->post($this->identityUrl.'/internal/v1/principals/exchange',
            ['headers' => ['X-CSRF-TOKEN' => $csrf, 'Authorization' => 'Bearer '.$this->identityBearer], 'json' => $exchange])->getStatusCode());
        $this->assertSame(200, $client->post($this->identityUrl.'/identity/login', ['headers' => ['X-CSRF-TOKEN' => $csrf],
            'json' => ['email' => $this->login['email'], 'password' => $this->login['password']]])->getStatusCode());
        $csrf = json_decode((string) $client->get($this->identityUrl.'/identity/csrf')->getBody(), true)['csrf_token'];
        $this->sentinels[] = $csrf;
        foreach ($client->getConfig('cookies')->toArray() as $cookie) {
            $this->sentinels[] = $cookie['Value'];
        }
        $body = $this->browserBody();
        foreach (['approve', 'approve', 'approval-status'] as $action) {
            $input = $action === 'approve' ? $body : array_intersect_key($body, array_flip(['operation_id', 'verification_id', 'ministry_id']));
            $response = $client->post($this->identityUrl.'/identity/government/vetting/'.$action, ['headers' => ['X-CSRF-TOKEN' => $csrf], 'json' => $input]);
            $this->assertSame(503, $response->getStatusCode());
            $reply = (string) $response->getBody();
            $this->assertSame('unavailable', json_decode($reply, true)['code']);
            $this->assertSame($body['operation_id'], json_decode($reply, true)['operation_id']);
            $this->assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
            $this->assertTrue($this->secretsAbsent($reply));
        }
        $changed = $client->post($this->identityUrl.'/identity/government/vetting/approve', ['headers' => ['X-CSRF-TOKEN' => $csrf], 'json' => array_replace($body, ['review_notes' => 'changed'])]);
        $this->assertSame(409, $changed->getStatusCode());
        $snapshot = $this->fixture('inspect', ['operation_id' => $body['operation_id']]);
        $this->assertCount(6, $snapshot['credentials']);
        $audiences = array_values(array_unique(array_column($snapshot['credentials'], 'audience')));
        sort($audiences);
        $this->assertSame(['files', 'government'], $audiences);
        $this->assertCount(1, array_unique(array_column($snapshot['credentials'], 'session_id')));
        $this->assertSame([$this->reviewer], array_values(array_unique(array_column($snapshot['credentials'], 'account_id'))));
        $this->assertTrue($this->secretsAbsent(json_encode($snapshot['credentials'])));
        $this->assertTrue($this->secretsAbsent(json_encode($snapshot['references'])));
        $this->assertCount(1, $snapshot['references']);
        $this->assertNoEffects();
    }

    public function test_real_pair_audience_account_revision_and_caller_negatives(): void
    {
        $pair = $this->pair();
        $this->assertSame(503, $this->send($pair));
        $other = $this->fixture('issue', ['account' => $this->candidate]);
        foreach ([['g' => $pair['f'], 'f' => $pair['g']], ['g' => $pair['g'], 'f' => $other['f']],
            ['g' => 'forged', 'f' => $pair['f']], ['g' => $pair['g'], 'f' => 'forged']] as $invalid) {
            $this->assertSame(403, $this->send($invalid));
        }
        $this->assertSame(403, $this->send($pair, bearer: str_repeat('n', 48)));
        $this->assertSame(401, $this->send($pair, bearer: bin2hex(random_bytes(24))));
        $this->fixture('revision');
        $new = $this->pair();
        $this->assertSame(403, $this->send(['g' => $pair['g'], 'f' => $new['f']]));
        $this->assertSame(503, $this->send($new));
        $this->fixture('revoke');
        $this->assertSame(403, $this->send($new));
        $this->assertNoEffects();
    }

    public function test_concurrent_interactive_references_survive_final_session_saves_and_capacity_stays_bounded(): void
    {
        $client = new Client(['http_errors' => false, 'cookies' => new CookieJar]);
        $csrf = json_decode((string) $client->get($this->identityUrl.'/identity/csrf')->getBody(), true)['csrf_token'];
        $this->assertSame(200, $client->post($this->identityUrl.'/identity/login', ['headers' => ['X-CSRF-TOKEN' => $csrf],
            'json' => ['email' => $this->login['email'], 'password' => $this->login['password']]])->getStatusCode());
        $csrf = json_decode((string) $client->get($this->identityUrl.'/identity/csrf')->getBody(), true)['csrf_token'];
        $a = $this->browserBody();
        $b = $this->browserBody();
        $url = $this->identityUrl.'/identity/government/vetting/approve';
        $responses = Utils::unwrap([
            $client->postAsync($url, ['headers' => ['X-CSRF-TOKEN' => $csrf], 'json' => $a]),
            $client->postAsync($url, ['headers' => ['X-CSRF-TOKEN' => $csrf], 'json' => $b]),
        ]);
        foreach ($responses as $index => $response) {
            $reply = (string) $response->getBody();
            $this->assertSame(503, $response->getStatusCode(), $reply);
            // A session-lock timeout is also a 503 but carries no operation id: only the owner's own answer counts here.
            $this->assertSame([$a, $b][$index]['operation_id'], json_decode($reply, true)['operation_id'] ?? null, $reply);
        }
        $references = $this->fixture('inspect', ['operation_id' => $a['operation_id']])['references'];
        $this->assertCount(2, $references);
        $this->assertSame([$a['operation_id'], $b['operation_id']], array_values(array_intersect([$a['operation_id'], $b['operation_id']], array_keys($references))));
        $this->assertSame(409, $client->post($url, ['headers' => ['X-CSRF-TOKEN' => $csrf], 'json' => array_replace($a, ['review_notes' => 'changed'])])->getStatusCode());
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(503, $client->post($url, ['headers' => ['X-CSRF-TOKEN' => $csrf], 'json' => $this->browserBody()])->getStatusCode());
        }
        $this->assertSame(409, $client->post($url, ['headers' => ['X-CSRF-TOKEN' => $csrf], 'json' => $this->browserBody()])->getStatusCode());
        $this->assertCount(4, $this->fixture('inspect', ['operation_id' => $a['operation_id']])['references']);
        $this->assertNoEffects();
    }

    public function test_current_reviewer_candidate_foreign_object_ministry_state_and_revision_policy(): void
    {
        $pair = $this->pair();
        $this->assertSame(503, $this->send($pair));
        $this->fixture('setup', ['account' => $this->candidate]);
        $this->assertSame(403, $this->send($this->fixture('issue', ['account' => $this->candidate])));
        $this->assertSame(403, $this->send($pair, ['scope' => ['id' => CallContext::uuid()]]));
        $this->assertSame(403, $this->send($pair, ['payload' => ['verification_id' => CallContext::uuid()]]));
        $this->assertSame(409, $this->send($pair, ['expected_revision' => 9]));
        // Separate committed state fixtures; never bypass the named FSM to mutate an existing status.
        foreach ([['prescreen_completed' => false], ['status' => 'submitted'], ['status' => 'prescreen_hold'],
            ['status' => 'changes_requested'], ['status' => 'withdrawn'], ['basis_file_id' => null]] as $change) {
            $unready = MinistryStaffVerification::factory()->create($change + ['user_id' => $this->candidate, 'submitted_by' => $this->candidate,
                'status' => 'in_review', 'prescreen_completed' => true, 'basis_file_id' => CallContext::uuid()]);
            $this->before = $this->counts();
            $this->assertSame(403, $this->send($pair, ['scope' => ['id' => $unready->ministry_id], 'payload' => ['verification_id' => $unready->id]]));
            $this->assertNoEffects();
        }
        $this->fixture('admin_loss');
        $this->assertSame(403, $this->send($pair));
        $this->assertSame(403, $this->send($pair, status: true));
        $this->assertNoEffects();
    }

    public function test_single_header_exact_payload_and_missing_context_cannot_leak_between_same_process_requests(): void
    {
        $pair = $this->pair();
        $body = $this->envelope($pair);
        foreach ([[], ['', ''], [$pair['f'], $pair['f']], [str_repeat('x', 4097)], [$pair['f'].','.$pair['f']], ["abc\r\ndef"], [' ']] as $headers) {
            $this->assertSame(403, $this->local($body, $headers));
        }
        $this->assertSame(503, $this->local($body, [$pair['f']]));
        $this->assertSame(403, $this->local($body, []));
        foreach (['actor_id', 'actor_credential', 'url', 'audience', 'headers', 'file_version_ids', 'request_hash'] as $field) {
            $bad = $body;
            $bad['payload'][$field] = 'injected';
            $this->assertSame(422, $this->local($bad, [$pair['f']]));
        }
        $kernel = app(ReviewerAdmissionHandlers::class)->kernel(null);
        $this->assertSame(403, $kernel->handle('POST', '/internal/v1/vetting/approve', ['authorization' => 'Bearer '.$this->serviceBearer], json_encode($body))->status);
        $context = new ReviewerActorContext($pair['g'], $pair['f']);
        $this->assertTrue($this->secretsAbsent(print_r($context, true)));
        try {
            serialize($context);
            $this->fail('Context was serialized.');
        } catch (LogicException) {
            $context->clear();
        }
        $this->assertNull($context->government());
        $this->assertNull($context->files());
        $this->assertNoEffects();
    }

    public function test_all_actual_identity_reads_run_outside_sql_locks_and_ambient_transaction_rejects_before_network(): void
    {
        $pair = $this->pair();
        $reads = 0;
        $loseAdmin = false;
        config()->set('database.connections.admission_probe', config('database.connections.pgsql'));
        $stack = HandlerStack::create();
        $stack->push(function ($next) use (&$reads, &$loseAdmin) {
            return function ($request, $options) use ($next, &$reads, &$loseAdmin) {
                $reads++;
                $this->assertSame(0, DB::transactionLevel());
                DB::connection('admission_probe')->transaction(function ($probe): void {
                    $this->assertNotEmpty($probe->select('SELECT id FROM idt_ministry_staff_verifications WHERE id = ? FOR UPDATE NOWAIT', [$this->verification->id]));
                });
                if ($loseAdmin && str_ends_with($request->getUri()->getPath(), '/is-platform-administrator')) {
                    // Mutation commits on the actual Identity connection while the real outgoing owner read is paused.
                    $this->fixture('admin_loss');
                }

                return $next($request, $options);
            };
        });
        $wire = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('government', 'identity', $this->identityUrl, $this->identityBearer, true), http: new Client(['handler' => $stack]));
        $this->app->instance(ReviewerPrincipalValidator::class, new ReviewerPrincipalValidator($wire));
        $this->app->instance(AccountReader::class, new HttpIdentityAccountReader($wire, fn ($purpose) => new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose])));
        $this->assertSame(503, $this->local($this->envelope($pair), [$pair['f']]));
        $this->assertSame(4, $reads, 'G, F, current admin and candidate existence each used actual HTTP.');
        DB::transaction(function () use ($pair): void {
            $this->assertSame(503, $this->local($this->envelope($pair), [$pair['f']]));
        });
        $this->assertSame(4, $reads);
        $loseAdmin = true;
        $this->assertSame(403, $this->local($this->envelope($pair), [$pair['f']]));
        $this->assertSame(7, $reads, 'Current role loss after both validations is observed before any result access.');
        DB::disconnect('admission_probe');
        $this->assertNoEffects();
    }

    public function test_blocked_merged_deleted_and_expired_accounts_deny_with_actual_online_validation(): void
    {
        foreach (['blocked', 'merged', 'deleted', 'expire'] as $action) {
            $account = $this->fixture('new')['account'];
            $pair = $this->fixture('issue', ['account' => $account]);
            $this->sentinels[] = $pair['g'];
            $this->sentinels[] = $pair['f'];
            $this->assertSame(503, $this->send($pair));
            $this->fixture($action, ['account' => $account, 'target' => $this->candidate]);
            $this->assertSame(403, $this->send($pair));
        }
        $this->assertNoEffects();
    }

    public function test_non_platform_context_denies_before_principal_io(): void
    {
        $pair = $this->pair();
        $body = $this->envelope($pair);
        $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
        $request = new OperationRequest($catalog->operation('government.vetting.approve'),
            new CallerIdentity('identity', 'test', ['government.vetting.approve']),
            $body['operation_id'], $body['correlation_id'], null, $pair['g'], $body['scope'], 0, null, $body['payload']);
        $context = new ReviewerActorContext($pair['g'], $pair['f']);
        try {
            app(TenantContext::class)->runFor(new TenantKey('school', CallContext::uuid()),
                fn () => app(ReviewerAdmission::class)->authorize($request, $context));
            $this->fail('Non-platform reviewer context was admitted.');
        } catch (WireException $error) {
            $this->assertSame('forbidden', $error->error->value);
        } finally {
            $context->clear();
        }
        $this->assertNoEffects();
    }

    private function local(array $body, array $filesHeaders): int
    {
        $request = Request::create('/internal/v1/vetting/approve', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body));
        $request->headers->set('Authorization', 'Bearer '.$this->serviceBearer);
        $request->headers->set('X-Edufy-Files-Actor-Credential', $filesHeaders);

        return app(ReviewerAdmissionController::class)($request)->getStatusCode();
    }

    private function send(array $pair, array $change = [], ?string $bearer = null, bool $status = false): int
    {
        $body = array_replace_recursive($this->envelope($pair, $status), $change);
        $response = (new Client(['http_errors' => false]))->post($this->governmentUrl.'/internal/v1/vetting/'.($status ? 'approval-status' : 'approve'), [
            'headers' => ['Authorization' => 'Bearer '.($bearer ?? $this->serviceBearer), 'X-Edufy-Files-Actor-Credential' => $pair['f']], 'json' => $body]);
        $this->assertTrue($this->secretsAbsent((string) $response->getBody()));

        return $response->getStatusCode();
    }

    private function envelope(array $pair, bool $status = false): array
    {
        $id = CallContext::uuid();
        $envelope = (new CallContext($id, CallContext::uuid(), ['type' => 'government', 'owner' => 'government',
            'id' => $this->verification->ministry_id, 'purpose' => $status ? 'vetting.approval_status' : 'vetting.approve'],
            $pair['g'], expectedRevision: $status ? null : 0))->envelope(['verification_id' => $this->verification->id]
                + ($status ? ['approval_operation_id' => $id] : ['basis_verified' => true, 'review_notes' => null]), ! $status);
        $envelope['payload'] = (array) $envelope['payload'];

        return $envelope;
    }

    private function browserBody(): array
    {
        return ['operation_id' => CallContext::uuid(), 'verification_id' => $this->verification->id, 'ministry_id' => $this->verification->ministry_id,
            'expected_revision' => 0, 'basis_verified' => true, 'review_notes' => null];
    }

    private function pair(): array
    {
        $pair = $this->fixture('issue');
        $this->sentinels[] = $pair['g'];
        $this->sentinels[] = $pair['f'];

        return $pair;
    }

    private function fixture(string $action, array $input = []): array
    {
        return $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/government-reviewer-admission.php',
            $input + ['account' => $this->reviewer, 'action' => $action]);
    }

    private function counts(): array
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), function (): array {
            $audit = (new class extends Model {})->setTable('carrier_audit')->newQuery()->whereNull('carrier_audit.school_id');
            $outbox = (new class extends Model {})->setTable('carrier_outbox')->newQuery()
                ->where('origin_scope_type', 'platform')->whereNull('origin_scope_id');

            return ['membership' => MinistryStaff::query()->count(),
                'verification' => MinistryStaffVerification::query()->count(), 'audit' => $audit->count(), 'outbox' => $outbox->count()];
        });
    }

    private function assertNoEffects(): void
    {
        $this->assertSame($this->before, $this->counts());
        $this->assertSame('in_review', $this->verification->fresh()->status);
        $this->assertNull($this->verification->fresh()->reviewed_by);
        $logs = glob(storage_path('logs/*')) ?: [];
        foreach ($logs as $log) {
            if (is_file($log)) {
                $this->assertTrue($this->secretsAbsent(file_get_contents($log)));
            }
        }
    }

    private function secretsAbsent(string $text): bool
    {
        foreach ($this->sentinels as $secret) {
            if ($secret !== '' && str_contains($text, $secret)) {
                return false;
            }
        }

        return true;
    }

    private function env(string $key, string $value): void
    {
        $this->environment[$key] = getenv($key);
        putenv($key.'='.$value);
    }
}
