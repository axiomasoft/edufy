<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Identity\Application\Principals\ValidateActorCredential;
use Identity\Application\ReviewerRelay\RelayReviewerApproval;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Clients\Government\ReviewerAdmissionClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Actual Identity session/login/issuance; explicit transport probe, not distributed Government acceptance. */
final class ReviewerRelayOwnerTest extends ServiceTestCase
{
    private array $sent = [];

    private string $password;

    private string $csrf;

    private User $reviewer;

    private string $bearer;

    private array $cookieSecrets = [];

    private ?string $failure = null;

    private ?\Closure $reply = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
        $this->assertSame('identity_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->password = bin2hex(random_bytes(24));
        $this->reviewer = User::factory()->create(['password' => Hash::make($this->password), 'is_platform_admin' => true]);
        $this->bearer = bin2hex(random_bytes(24));
        $stack = HandlerStack::create(function ($request, $options) {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame(0.5, $options['connect_timeout']);
            $this->assertSame(8.0, $options['timeout']);
            $this->assertFalse($options['allow_redirects']);
            $this->assertTrue($options['verify']);
            $this->assertFalse($request->hasHeader('Cookie'));
            $this->assertFalse($request->hasHeader('X-CSRF-TOKEN'));
            $this->assertTrue($request->getHeaderLine('Authorization') === 'Bearer '.$this->bearer);
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $g = $body['actor_credential'];
            $f = $request->getHeaderLine('X-Edufy-Files-Actor-Credential');
            $validator = app(ValidateActorCredential::class);
            $this->assertTrue($validator->execute($g, 'government')['account_id'] === $this->reviewer->id);
            $this->assertTrue($validator->execute($f, 'files')['account_id'] === $this->reviewer->id);
            $this->assertNull($validator->execute($g, 'files'));
            $this->assertNull($validator->execute($f, 'government'));
            $ref = session()->get(RelayReviewerApproval::REFERENCES)[$body['operation_id']] ?? null;
            $this->assertTrue(is_array($ref), 'Reference must be saved before IO.');
            $this->sent[] = ['g' => $g, 'f' => $f, 'body' => $body, 'ref' => $ref];
            if ($this->failure === 'connect') {
                throw new ConnectException('transport sentinel '.$g.$f.$this->bearer, $request);
            }
            if ($this->failure === 'timeout') {
                throw new RequestException('transport sentinel '.$g.$f.$this->bearer, $request);
            }
            if ($this->reply !== null) {
                $reply = ($this->reply)($body);

                return Create::promiseFor($reply instanceof Response ? $reply
                    : new Response(200, ['Content-Type' => 'application/json'], json_encode($reply, JSON_THROW_ON_ERROR)));
            }

            return Create::promiseFor(new Response(501, ['Content-Type' => 'application/json'], json_encode([
                'code' => 'not_implemented', 'operation_id' => $body['operation_id'], 'correlation_id' => $body['correlation_id'],
                'retryable' => false, 'outcome' => 'not_applied', 'details' => [],
            ], JSON_THROW_ON_ERROR)));
        });
        $this->app->instance(ReviewerAdmissionClient::class, new ReviewerAdmissionClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('identity', 'government', 'http://government.fixture', $this->bearer, true), new Client(['handler' => $stack])));
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_real_login_fixed_issuance_stable_reference_status_and_redacted_transport_failures(): void
    {
        $this->login();
        $body = $this->body();
        $body['review_notes'] = 'private note '.bin2hex(random_bytes(12));
        foreach ([null, 'connect', 'timeout', null] as $failure) {
            $this->failure = $failure;
            $response = $this->postJson('/identity/government/vetting/approve', $body);
            $this->assertSame($failure === null ? 501 : 503, $response->status());
            $this->assertSame($body['operation_id'], $response->json('operation_id'));
            $this->assertSame($failure === 'timeout' ? 'unknown' : 'not_applied', $response->json('outcome'));
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertTrue($this->secretsAbsent($response->getContent()));
        }
        $this->assertCount(4, $this->sent);
        $this->assertSame($this->sent[0]['ref'], $this->sent[3]['ref']);
        $this->assertTrue($this->sent[0]['g'] !== $this->sent[3]['g']);
        $refs = json_encode(session()->get(RelayReviewerApproval::REFERENCES));
        $this->assertTrue($this->secretsAbsent($refs));
        $this->assertFalse(str_contains($refs, $body['review_notes']));
        $this->assertFalse(str_contains($refs, session()->getId()));
        $this->assertTrue($this->secretsAbsent(json_encode(DB::table('idt_login_sessions')->get())));
        $this->assertTrue($this->secretsAbsent(json_encode(DB::table('idt_actor_credentials')->get())));
        $status = array_intersect_key($body, array_flip(['operation_id', 'verification_id', 'ministry_id']));
        $this->postJson('/identity/government/vetting/approval-status', $status)->assertStatus(501);
        $last = end($this->sent)['body'];
        $this->assertSame(['verification_id' => $body['verification_id'], 'approval_operation_id' => $body['operation_id']], $last['payload']);
        $this->assertArrayNotHasKey('expected_revision', $last);
        $this->assertSame('vetting.approval_status', $last['scope']['purpose']);
        foreach (glob(storage_path('logs/*')) ?: [] as $log) {
            if (is_file($log)) {
                $this->assertTrue($this->secretsAbsent(file_get_contents($log)));
            }
        }
    }

    public function test_validated_approval_and_actor_bound_status_are_delivered_without_secrets(): void
    {
        $this->login();
        $body = $this->body();
        $this->reply = static fn ($wire) => ['operation_id' => $wire['operation_id'], 'status' => 'done', 'revision' => 0,
            'data' => ['result' => ['verification_id' => $wire['payload']['verification_id'], 'status' => 'approved']]];
        $this->postJson('/identity/government/vetting/approve', $body)->assertOk()->assertExactJson([
            'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => 0,
            'data' => ['result' => ['verification_id' => $body['verification_id'], 'status' => 'approved']],
        ]);
        $this->reply = static fn ($wire) => ['operation_id' => $wire['operation_id'], 'status' => 'done', 'revision' => 0,
            'data' => ['result' => ['approval_operation_id' => $wire['payload']['approval_operation_id'], 'state' => 'approved']]];
        $response = $this->postJson('/identity/government/vetting/approval-status', array_intersect_key($body, array_flip(['operation_id', 'verification_id', 'ministry_id'])))
            ->assertOk()->assertJsonPath('data.result.approval_operation_id', $body['operation_id'])->assertJsonPath('data.result.state', 'approved');
        $this->assertTrue($this->secretsAbsent($response->getContent()));
        $this->assertTrue($this->secretsAbsent(json_encode(session()->get(RelayReviewerApproval::REFERENCES))));
    }

    public function test_malformed_or_mismatched_owner_success_never_escapes_the_relay(): void
    {
        $this->login();
        $body = $this->body();
        foreach (['operation', 'verification', 'revision', 'status', 'extra', 'secret'] as $fault) {
            $this->reply = function ($wire) use ($fault): array {
                $reply = ['operation_id' => $wire['operation_id'], 'status' => 'done', 'revision' => 0,
                    'data' => ['result' => ['verification_id' => $wire['payload']['verification_id'], 'status' => 'approved']]];
                match ($fault) {
                    'operation' => $reply['operation_id'] = CallContext::uuid(),
                    'verification' => $reply['data']['result']['verification_id'] = CallContext::uuid(),
                    'revision' => $reply['revision'] = 1,
                    'status' => $reply['status'] = 'pending',
                    'extra' => $reply['data']['secret'] = $wire['actor_credential'],
                    'secret' => $reply['data']['result']['verification_id'] = $wire['actor_credential'],
                };

                return $reply;
            };
            $response = $this->postJson('/identity/government/vetting/approve', $body)->assertStatus(503)
                ->assertJsonPath('code', 'contract_violation')->assertJsonPath('outcome', 'unknown');
            $this->assertTrue($this->secretsAbsent($response->getContent()));
        }
        $this->reply = static fn ($wire) => ['operation_id' => $wire['operation_id'], 'status' => 'done', 'revision' => 0,
            'data' => ['result' => ['approval_operation_id' => CallContext::uuid(), 'state' => 'approved']]];
        $this->postJson('/identity/government/vetting/approval-status', array_intersect_key($body, array_flip(['operation_id', 'verification_id', 'ministry_id'])))
            ->assertStatus(503)->assertJsonPath('code', 'contract_violation');
    }

    public function test_csrf_session_exact_json_injection_and_same_s_conflicts_precede_transport(): void
    {
        $body = $this->body();
        $this->postJson('/identity/government/vetting/approve', $body)->assertStatus(419)->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/identity/government/vetting/approve', $body, ['X-CSRF-TOKEN' => 'wrong-csrf'])->assertStatus(419);
        $this->csrf = $this->get('/identity/csrf')->json('csrf_token');
        $this->withHeader('X-CSRF-TOKEN', $this->csrf)->postJson('/identity/government/vetting/approve', $body)->assertStatus(401);
        $this->login();
        $this->postJson('/identity/government/vetting/approve?audience=files', $body)->assertStatus(422);
        $this->postJson('/identity/government/vetting/approve', $body, ['Authorization' => 'Bearer injected'])->assertStatus(422);
        $this->postJson('/identity/government/vetting/approve', $body, ['X-Edufy-Files-Actor-Credential' => 'injected'])->assertStatus(422);
        foreach (['actor_id', 'account_id', 'audience', 'url', 'headers', 'actor_credential', 'file_version_ids', 'edge'] as $key) {
            $this->postJson('/identity/government/vetting/approve', $body + [$key => 'injected'])->assertStatus(422);
        }
        foreach ([['basis_verified' => false], ['basis_verified' => 1], ['expected_revision' => '0'], ['expected_revision' => -1],
            ['review_notes' => str_repeat('я', 2001)], ['operation_id' => 'bad']] as $change) {
            $this->postJson('/identity/government/vetting/approve', array_replace($body, $change))->assertStatus(422);
        }
        $this->assertCount(0, $this->sent);
        $this->postJson('/identity/government/vetting/approve', $body)->assertStatus(501);
        $this->postJson('/identity/government/vetting/approve', array_replace($body, ['review_notes' => 'changed']))->assertStatus(409);
        $this->reviewer = User::factory()->create(['password' => Hash::make($this->password), 'is_platform_admin' => true]);
        $this->login();
        $this->postJson('/identity/government/vetting/approve', $body)->assertStatus(409);
        $this->assertCount(1, $this->sent);
    }

    public function test_opt_in_diagnostics_distinguish_failed_owner_branches_without_secrets_or_retries(): void
    {
        $this->login();
        $body = $this->body();
        $body['review_notes'] = 'request-body-sentinel-'.bin2hex(random_bytes(12));
        $log = tempnam(sys_get_temp_dir(), 'gdet-identity-');
        $previousLog = ini_get('error_log');
        $previousEnv = getenv('APP_ENV');
        $previousFlag = getenv('EDUFY_GDET_DIAGNOSTIC');
        try {
            ini_set('error_log', $log);
            putenv('APP_ENV=testing');
            putenv('EDUFY_GDET_DIAGNOSTIC=1');
            $cases = [
                ['wire', 'valid_wire_error', 503, true, true, 'unavailable', 'unknown', true],
                ['status', 'invalid_wire_error', 503, true, false, 'unavailable', 'unknown', true],
                ['operation', 'invalid_wire_error', 503, true, false, 'unavailable', 'unknown', true],
                ['html', 'non_wire_http', 503, false, false, 'unavailable', 'unknown', true],
                ['schema', 'invalid_success', 200, false, false, 'contract_violation', 'unknown', false],
                ['success_operation', 'invalid_success', 200, false, false, 'contract_violation', 'unknown', false],
                ['connect', 'transport_connect', null, null, null, 'unavailable', 'not_applied', true],
                ['timeout', 'transport_exception', null, null, null, 'timeout', 'unknown', true],
            ];
            foreach ($cases as $index => [$fault, $classification, $http, $schema, $semantics, $code, $outcome, $retryable]) {
                $this->failure = in_array($fault, ['connect', 'timeout'], true) ? $fault : null;
                $this->reply = function ($wire) use ($fault): Response {
                    $error = ['code' => $fault === 'status' ? 'forbidden' : 'unavailable',
                        'operation_id' => $fault === 'operation' ? CallContext::uuid() : $wire['operation_id'],
                        'correlation_id' => $wire['correlation_id'], 'retryable' => true, 'outcome' => 'unknown',
                        'details' => [['pointer' => '/'.$wire['actor_credential'], 'reason' => 'private.sentinel']]];
                    if ($fault === 'html') {
                        return new Response(503, ['X-Secret' => $this->bearer], '<html>response-body-sentinel '.$wire['actor_credential'].'</html>');
                    }
                    if (in_array($fault, ['schema', 'success_operation'], true)) {
                        return new Response(200, [], json_encode(['operation_id' => CallContext::uuid(), 'status' => 'done', 'revision' => 0,
                            'data' => ['result' => ['verification_id' => $fault === 'schema' ? $wire['actor_credential'] : $wire['payload']['verification_id'], 'status' => 'approved']]], JSON_THROW_ON_ERROR));
                    }

                    return new Response(503, [], json_encode($error, JSON_THROW_ON_ERROR));
                };
                $response = $this->postJson('/identity/government/vetting/approve', $body)->assertStatus(503)->assertExactJson([
                    'operation_id' => $body['operation_id'], 'code' => $code, 'outcome' => $outcome, 'retryable' => $retryable,
                ]);
                $this->assertCount($index + 1, $this->sent, 'Each explicit attempt makes exactly one Government call.');
                $lines = file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                $this->assertCount($index + 1, $lines);
                $record = json_decode(substr($lines[$index], strpos($lines[$index], '{')), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(['event' => 'gdet.owner_failure', 'operation' => 'government.vetting.approve', 'operation_id' => $body['operation_id'],
                    'http_status' => $http, 'classification' => $classification, 'error_schema_valid' => $schema,
                    'error_semantics_valid' => $semantics, 'code' => $code, 'outcome' => $outcome], $record);
                $surface = file_get_contents($log).$response->getContent();
                $this->assertTrue($this->secretsAbsent($surface));
                foreach ([$body['review_notes'], 'transport sentinel', 'response-body-sentinel', 'private.sentinel'] as $secret) {
                    $this->assertFalse(str_contains($surface, $secret), 'Diagnostic contains a private value.');
                }
            }
            $this->failure = null;
            $this->reply = static fn ($wire) => ['operation_id' => $wire['operation_id'], 'status' => 'done', 'revision' => 0,
                'data' => ['result' => ['verification_id' => $wire['payload']['verification_id'], 'status' => 'approved']]];
            $this->postJson('/identity/government/vetting/approve', $body)->assertOk();
            $this->assertCount(8, file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 'Success must be silent.');
            $this->assertCount(9, $this->sent);
        } finally {
            ini_set('error_log', $previousLog);
            putenv($previousEnv === false ? 'APP_ENV' : 'APP_ENV='.$previousEnv);
            putenv($previousFlag === false ? 'EDUFY_GDET_DIAGNOSTIC' : 'EDUFY_GDET_DIAGNOSTIC='.$previousFlag);
            unlink($log);
        }
    }

    public function test_diagnostics_require_both_testing_environment_and_exact_opt_in(): void
    {
        $this->login();
        $body = $this->body();
        $log = tempnam(sys_get_temp_dir(), 'gdet-identity-gate-');
        $previousLog = ini_get('error_log');
        $previousEnv = getenv('APP_ENV');
        $previousFlag = getenv('EDUFY_GDET_DIAGNOSTIC');
        try {
            ini_set('error_log', $log);
            foreach ([['production', '1'], ['testing', null], ['testing', '0'], ['testing', 'true']] as [$environment, $flag]) {
                putenv('APP_ENV='.$environment);
                putenv($flag === null ? 'EDUFY_GDET_DIAGNOSTIC' : 'EDUFY_GDET_DIAGNOSTIC='.$flag);
                $this->postJson('/identity/government/vetting/approve', $body)->assertStatus(501)->assertJsonPath('code', 'not_implemented');
            }
            $this->assertSame('', file_get_contents($log));
            $this->assertCount(4, $this->sent);
        } finally {
            ini_set('error_log', $previousLog);
            putenv($previousEnv === false ? 'APP_ENV' : 'APP_ENV='.$previousEnv);
            putenv($previousFlag === false ? 'EDUFY_GDET_DIAGNOSTIC' : 'EDUFY_GDET_DIAGNOSTIC='.$previousFlag);
            unlink($log);
        }
    }

    public function test_session_capacity_and_rate_are_bounded_without_evicting_unknown_references(): void
    {
        $this->login();
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/identity/government/vetting/approve', $this->body())->assertStatus(501);
        }
        $this->postJson('/identity/government/vetting/approve', $this->body())->assertStatus(409);
        $this->assertCount(4, session()->get(RelayReviewerApproval::REFERENCES));
        $body = $this->sent[0]['body'];
        $retry = ['operation_id' => $body['operation_id'], 'verification_id' => $body['payload']['verification_id'],
            'ministry_id' => $body['scope']['id'], 'basis_verified' => true, 'expected_revision' => 0, 'review_notes' => null];
        session()->put('government_reviewer_rate', ['minute' => intdiv(time(), 60), 'count' => 10]);
        session()->save();
        $this->postJson('/identity/government/vetting/approve', $retry)->assertStatus(429);
        $this->assertCount(4, $this->sent);
    }

    public function test_missing_transport_configuration_never_preempts_input_or_current_session_admission(): void
    {
        $resolved = 0;
        $this->app->forgetInstance(ReviewerAdmissionClient::class);
        $this->app->bind(ReviewerAdmissionClient::class, function () use (&$resolved): never {
            $resolved++;
            throw new WireException(ErrorCode::Unavailable);
        });
        $csrfResponse = $this->get('/identity/csrf');
        $this->csrf = $csrfResponse->json('csrf_token');
        foreach ($csrfResponse->headers->getCookies() as $cookie) {
            $this->withUnencryptedCookies([$cookie->getName() => $cookie->getValue()]);
        }
        $body = $this->body();
        $this->withHeader('X-CSRF-TOKEN', $this->csrf)->postJson('/identity/government/vetting/approve', $body + ['actor_id' => 'injected'])->assertStatus(422);
        $this->postJson('/identity/government/vetting/approve', $body)->assertStatus(401);
        $this->assertSame(0, $resolved);
        $this->login();
        $this->postJson('/identity/government/vetting/approve', $body)->assertStatus(503);
        $this->assertSame(1, $resolved);
        $this->assertArrayHasKey($body['operation_id'], session()->get(RelayReviewerApproval::REFERENCES));
        $this->assertCount(0, $this->sent);
    }

    public function test_current_session_account_blocks_and_revocation_never_issue_or_relay(): void
    {
        $this->login();
        $this->reviewer->forceFill(['blocked_at' => now()])->save();
        $this->postJson('/identity/government/vetting/approve', $this->body())->assertStatus(401);
        $this->reviewer->forceFill(['blocked_at' => null, 'merged_into_id' => User::factory()->create()->id, 'merged_at' => now()])->save();
        $this->postJson('/identity/government/vetting/approve', $this->body())->assertStatus(401);
        $this->reviewer = User::factory()->create(['password' => Hash::make($this->password), 'is_platform_admin' => true]);
        $this->login();
        app(IdentitySessionGate::class)->revokeAccount($this->reviewer->id);
        $this->postJson('/identity/government/vetting/approve', $this->body())->assertStatus(401);
        $this->login();
        DB::table('idt_login_sessions')->where('account_id', $this->reviewer->id)->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/identity/government/vetting/approve', $this->body())->assertStatus(401);
        $this->login();
        $this->reviewer->delete();
        $this->postJson('/identity/government/vetting/approve', $this->body())->assertStatus(401);
        $this->assertCount(0, $this->sent);
    }

    private function login(): void
    {
        $csrfResponse = $this->get('/identity/csrf');
        $this->csrf = $csrfResponse->json('csrf_token');
        foreach ($csrfResponse->headers->getCookies() as $cookie) {
            $this->withUnencryptedCookies([$cookie->getName() => $cookie->getValue()]);
        }
        $login = $this->withHeader('X-CSRF-TOKEN', $this->csrf)->postJson('/identity/login', ['email' => $this->reviewer->email, 'password' => $this->password])->assertOk();
        foreach ($login->headers->getCookies() as $cookie) {
            $this->cookieSecrets[] = $cookie->getValue();
            $this->withUnencryptedCookies([$cookie->getName() => $cookie->getValue()]);
        }
        $this->csrf = $this->get('/identity/csrf')->json('csrf_token');
        $this->withHeader('X-CSRF-TOKEN', $this->csrf);
        $this->get('/identity/session')->assertOk()->assertJsonPath('account_id', $this->reviewer->id);
    }

    private function body(): array
    {
        return ['operation_id' => CallContext::uuid(), 'verification_id' => CallContext::uuid(), 'ministry_id' => CallContext::uuid(),
            'expected_revision' => 0, 'basis_verified' => true, 'review_notes' => null];
    }

    private function secretsAbsent(string $text): bool
    {
        $secrets = [$this->password, $this->csrf, $this->bearer, ...$this->cookieSecrets];
        foreach ($this->sent as $sent) {
            $secrets[] = $sent['g'];
            $secrets[] = $sent['f'];
        }
        foreach ($secrets as $secret) {
            if ($secret !== '' && str_contains($text, $secret)) {
                return false;
            }
        }

        return true;
    }
}
