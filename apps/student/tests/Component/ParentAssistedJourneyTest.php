<?php

declare(strict_types=1);

namespace Tests\Component;

use App\Workspace\StudentAssistedProcessRelayPort;
use App\Workspace\UnavailableStudentAssistedProcessRelay;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\SyntheticStudentAssistedProcessRelay;

require_once dirname(__DIR__).'/Fixtures/SyntheticStudentAssistedProcessRelay.php';

/**
 * I45 Student BFF package-assisted parent process proposals, explanations, confirmed actions,
 * data minimization, and guardian/consent revocation enforcement.
 */
final class ParentAssistedJourneyTest extends ServiceTestCase
{
    private const IDENTITY_VALIDATE_URL = 'https://identity.test/internal/v1/principals/validate';

    private SyntheticStudentAssistedProcessRelay $witness;

    private string $parentId;

    private string $studentId;

    private string $foreignStudentId;

    private string $schoolId;

    private string $processId;

    private string $aiCredential;

    private string $cookie;

    private string $expiresAt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        config([
            'student.auth_enabled' => true,
            'student.workspace_enabled' => true,
            'student.workspace_validate_identity' => false,
            'student.identity_url' => 'https://identity.test',
            'student.identity_service_credential' => 'fixture-identity-secret',
            'student.ai_url' => 'https://ai.test',
            'student.ai_service_credential' => 'fixture-ai-secret',
        ]);

        $this->parentId = (string) Str::uuid();
        $this->studentId = (string) Str::uuid();
        $this->foreignStudentId = (string) Str::uuid();
        $this->schoolId = (string) Str::uuid();
        $this->processId = (string) Str::uuid();
        $this->aiCredential = str_repeat('P', 43);
        $this->cookie = 'opaque-identity-cookie-p10-parent';
        $this->expiresAt = now()->addMinutes(15)->utc()->format('Y-m-d\TH:i:s\Z');

        $this->witness = new SyntheticStudentAssistedProcessRelay;
        $this->witness->authorizeActor(
            credential: $this->aiCredential,
            actorId: $this->parentId,
            schoolId: $this->schoolId,
            audience: 'parent',
            studentIds: [$this->studentId],
            consent: true,
        );
        $this->witness->seedProcess(
            processId: $this->processId,
            schoolId: $this->schoolId,
            processKind: 'parent_progress_explanation',
            factRevision: 'rev-parent-1',
            facts: [
                'attendance_summary' => 'Посещено 18 из 18 уроков',
                'internal_teacher_note' => 'Скрытая заметка педагога',
                'peer_comparison_ranking' => 'Топ 2 класса',
            ],
        );
    }

    public function test_default_unavailable_assisted_process_relay_fails_closed(): void
    {
        config(['student.ai_url' => null, 'student.ai_service_credential' => null]);
        $this->app->singleton(StudentAssistedProcessRelayPort::class, UnavailableStudentAssistedProcessRelay::class);

        $this->withAiSession()
            ->getJson('/student-api/v1/assisted-processes/'.$this->processId.'?'.http_build_query([
                'school_id' => $this->schoolId,
                'process_kind' => 'parent_progress_explanation',
                'audience' => 'parent',
                'student_id' => $this->studentId,
            ]))
            ->assertStatus(503)
            ->assertJson([
                'state' => 'unavailable',
                'reason' => 'assisted_process_protocol_unavailable',
            ]);
    }

    public function test_parent_assisted_process_view_minimizes_sensitive_fields_and_blocks_foreign_student_or_revoked_consent(): void
    {
        $this->app->instance(StudentAssistedProcessRelayPort::class, $this->witness);

        $reply = $this->withAiSession()
            ->getJson('/student-api/v1/assisted-processes/'.$this->processId.'?'.http_build_query([
                'school_id' => $this->schoolId,
                'process_kind' => 'parent_progress_explanation',
                'audience' => 'parent',
                'student_id' => $this->studentId,
            ]))
            ->assertOk()
            ->assertJson([
                'state' => 'ready',
                'process_id' => $this->processId,
                'audience' => 'parent',
                'student_id' => $this->studentId,
                'data_minimized' => true,
                'witness' => SyntheticStudentAssistedProcessRelay::WITNESS_KIND,
            ]);

        self::assertArrayNotHasKey('internal_teacher_note', $reply->json('proposal.facts') ?? []);
        self::assertArrayNotHasKey('peer_comparison_ranking', $reply->json('proposal.facts') ?? []);
        self::assertSame('Посещено 18 из 18 уроков', $reply->json('proposal.facts.attendance_summary'));

        // Foreign student is denied with 403
        $this->withAiSession()
            ->getJson('/student-api/v1/assisted-processes/'.$this->processId.'?'.http_build_query([
                'school_id' => $this->schoolId,
                'process_kind' => 'parent_progress_explanation',
                'audience' => 'parent',
                'student_id' => $this->foreignStudentId,
            ]))
            ->assertStatus(403)
            ->assertJson([
                'state' => 'denied',
                'reason' => 'guardian_student_visibility_denied',
            ]);

        // Confirm parent action + idempotent replay + reconcile
        $opId = (string) Str::uuid();
        $this->withAiSession()
            ->postJson('/student-api/v1/assisted-processes/'.$this->processId.'/actions', [
                'operation_id' => $opId,
                'school_id' => $this->schoolId,
                'process_kind' => 'parent_progress_explanation',
                'audience' => 'parent',
                'student_id' => $this->studentId,
                'action_id' => 'act-parent-ack-1',
                'fact_revision' => 'rev-parent-1',
                'proposal_digest' => 'sha256:parent-ack-1',
                'action_payload' => ['acknowledged' => true],
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'action_confirmed',
                'operation_id' => $opId,
                'official_grade_inferred' => false,
                'replayed' => false,
            ]);

        $this->withAiSession()
            ->postJson('/student-api/v1/assisted-processes/'.$this->processId.'/actions', [
                'operation_id' => $opId,
                'school_id' => $this->schoolId,
                'process_kind' => 'parent_progress_explanation',
                'audience' => 'parent',
                'student_id' => $this->studentId,
                'action_id' => 'act-parent-ack-1',
                'fact_revision' => 'rev-parent-1',
                'proposal_digest' => 'sha256:parent-ack-1',
                'action_payload' => ['acknowledged' => true],
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'action_confirmed',
                'operation_id' => $opId,
                'replayed' => true,
            ]);

        $this->withAiSession()
            ->getJson('/student-api/v1/assisted-processes/'.$this->processId.'/actions/'.$opId)
            ->assertOk()
            ->assertJson([
                'state' => 'action_confirmed',
                'operation_id' => $opId,
            ]);

        // Revoking personal_data consent blocks subsequent parent view with 403 consent_revoked
        $this->witness->authorizeActor(
            credential: $this->aiCredential,
            actorId: $this->parentId,
            schoolId: $this->schoolId,
            audience: 'parent',
            studentIds: [$this->studentId],
            consent: false,
        );

        $this->withAiSession()
            ->getJson('/student-api/v1/assisted-processes/'.$this->processId.'?'.http_build_query([
                'school_id' => $this->schoolId,
                'process_kind' => 'parent_progress_explanation',
                'audience' => 'parent',
                'student_id' => $this->studentId,
            ]))
            ->assertStatus(403)
            ->assertJson([
                'state' => 'consent_revoked',
                'reason' => 'personal_data_consent_required',
            ]);
    }

    public function test_read_projection_removes_nested_fields_from_unsanitized_relay_reply(): void
    {
        $this->app->instance(StudentAssistedProcessRelayPort::class, $this->witness);
        $this->witness->injectLeakedFields = true;

        $this->parentView()
            ->assertOk()
            ->assertJsonPath('state', 'ready')
            ->assertJsonPath('proposal.facts', ['attendance_summary' => 'Посещено 18 из 18 уроков'])
            ->assertJsonPath('proposal.suggested_action', 'confirm:parent_progress_explanation')
            ->assertJsonMissingPath('proposal.secret_leak')
            ->assertJsonMissingPath('nested_debug')
            ->assertJsonMissingPath('actor_credential');

        self::assertSame(1, $this->witness->readCalls);
    }

    public function test_unknown_relay_state_on_success_status_fails_closed(): void
    {
        $this->app->instance(StudentAssistedProcessRelayPort::class, $this->witness);
        $this->witness->viewState = 'unexpected';
        $this->witness->injectLeakedFields = true;

        $this->parentView()->assertStatus(503)->assertExactJson(['state' => 'unavailable']);

        self::assertSame(1, $this->witness->readCalls);
    }

    public function test_nested_authority_in_view_query_is_rejected_before_relay(): void
    {
        $this->app->instance(StudentAssistedProcessRelayPort::class, $this->witness);

        $this->parentView(['fact_revision' => ['role' => 'forged']])
            ->assertStatus(422)
            ->assertExactJson(['state' => 'denied', 'reason' => 'forged_authority_rejected']);

        self::assertSame(0, $this->witness->readCalls);
    }

    #[DataProvider('identityFailures')]
    public function test_identity_errors_clear_session_and_prevent_relay(int $identityStatus, int $status, string $state): void
    {
        config(['student.workspace_validate_identity' => true]);
        Http::fake([self::IDENTITY_VALIDATE_URL => Http::response([], $identityStatus)]);

        $this->assertIdentityRefusal($status, $state);

        Http::assertSentCount(1);
    }

    public static function identityFailures(): iterable
    {
        yield 'unauthenticated' => [401, 401, 'denied'];
        yield 'forbidden' => [403, 403, 'denied'];
        yield 'expired' => [419, 419, 'denied'];
        yield 'invalid' => [422, 422, 'denied'];
        yield 'unavailable' => [503, 503, 'unavailable'];
        yield 'malformed success' => [200, 503, 'unavailable'];
    }

    public function test_identity_timeout_clears_session_and_prevents_relay(): void
    {
        config(['student.workspace_validate_identity' => true]);
        Http::fake([self::IDENTITY_VALIDATE_URL => Http::failedConnection('cURL error 28: Operation timed out')]);

        $this->assertIdentityRefusal(503, 'unavailable');
    }

    public function test_null_identity_response_clears_session_and_prevents_relay(): void
    {
        config(['student.workspace_validate_identity' => true, 'student.identity_url' => null]);
        Http::fake();

        $this->assertIdentityRefusal(503, 'unavailable');

        Http::assertNothingSent();
    }

    public function test_identity_account_mismatch_clears_session_and_prevents_relay(): void
    {
        config(['student.workspace_validate_identity' => true]);
        $this->fakeIdentityProof((string) Str::uuid());

        $this->assertIdentityRefusal(503, 'unavailable');

        Http::assertSentCount(1);
    }

    #[DataProvider('invalidStoredAccountIds')]
    public function test_invalid_stored_account_id_clears_session_before_identity_validation(mixed $accountId): void
    {
        config(['student.workspace_validate_identity' => true]);
        $this->fakeIdentityProof($this->parentId);

        $this->assertIdentityRefusal(401, 'expired', ['account_id' => $accountId]);

        Http::assertNothingSent();
    }

    public static function invalidStoredAccountIds(): iterable
    {
        yield 'null' => [null];
        yield 'wrong type' => [42];
        yield 'invalid UUID' => ['invalid-account-id'];
    }

    public function test_valid_identity_proof_reaches_relay_and_production_omits_test_witness(): void
    {
        config(['student.workspace_validate_identity' => true]);
        $this->fakeIdentityProof($this->parentId);
        $this->app->instance(StudentAssistedProcessRelayPort::class, $this->witness);
        $environment = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->parentView()
                ->assertOk()
                ->assertJsonPath('state', 'ready')
                ->assertJsonMissingPath('witness')
                ->assertSessionHas('identity_proof.account_id', $this->parentId);
        } finally {
            $this->app['env'] = $environment;
        }

        Http::assertSentCount(1);
        self::assertSame(1, $this->witness->readCalls);
    }

    public function test_workspace_identity_validation_defaults_to_enabled(): void
    {
        $key = 'STUDENT_WORKSPACE_VALIDATE_IDENTITY';
        $processValue = getenv($key);
        $envValue = $_ENV[$key] ?? null;
        $serverValue = $_SERVER[$key] ?? null;
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
        try {
            $config = require dirname(__DIR__, 2).'/config/student.php';
            self::assertTrue($config['workspace_validate_identity']);
        } finally {
            if ($processValue !== false) {
                putenv($key.'='.$processValue);
            }
            if ($envValue !== null) {
                $_ENV[$key] = $envValue;
            }
            if ($serverValue !== null) {
                $_SERVER[$key] = $serverValue;
            }
        }
    }

    private function parentView(array $query = [], array $proofOverrides = []): TestResponse
    {
        return $this->withAiSession($proofOverrides)
            ->getJson('/student-api/v1/assisted-processes/'.$this->processId.'?'.http_build_query([
                'school_id' => $this->schoolId,
                'process_kind' => 'parent_progress_explanation',
                'audience' => 'parent',
                'student_id' => $this->studentId,
                ...$query,
            ]));
    }

    private function fakeIdentityProof(string $accountId): void
    {
        Http::fake([self::IDENTITY_VALIDATE_URL => Http::response([
            'status' => 'done',
            'outcome' => null,
            'error' => null,
            'data' => ['result' => [
                'account_id' => $accountId,
                'session_revision' => 1,
                'principal_revision' => 1,
                'expires_at' => $this->expiresAt,
            ]],
        ])]);
    }

    private function assertIdentityRefusal(int $status, string $state, array $proofOverrides = []): void
    {
        $this->app->instance(StudentAssistedProcessRelayPort::class, $this->witness);

        $this->parentView(proofOverrides: $proofOverrides)
            ->assertStatus($status)
            ->assertExactJson(['state' => $state])
            ->assertSessionMissing('identity_proof')
            ->assertSessionMissing('workspace_custody');

        self::assertSame(0, $this->witness->readCalls);
    }

    private function withAiSession(array $proofOverrides = []): self
    {
        return $this->withSession([
            'identity_proof' => [
                'audience' => 'ai',
                'credential' => $this->aiCredential,
                'expires_at' => $this->expiresAt,
                'cookie_hash' => hash('sha256', $this->cookie),
                'account_id' => $this->parentId,
                ...$proofOverrides,
            ],
            'workspace_custody' => ['session_id' => $this->processId],
        ])->withUnencryptedCookie('identity_session', $this->cookie);
    }
}
