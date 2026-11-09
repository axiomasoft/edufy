<?php

declare(strict_types=1);

namespace Tests\Component;

use App\Workspace\StudentTextJourneyRelayPort;
use App\Workspace\UnavailableStudentTextJourneyRelay;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Tests\Fixtures\SyntheticStudentTextJourneyRelay;

require_once dirname(__DIR__).'/Fixtures/SyntheticStudentTextJourneyRelay.php';

/**
 * I32 Student BFF end-to-end text learning journey turn submission, idempotent retry,
 * incremental turn history, turn status reconciliation, and fail-closed default binding.
 */
final class FirstTextLearningJourneyTest extends ServiceTestCase
{
    private SyntheticStudentTextJourneyRelay $witness;

    private string $studentId;

    private string $foreignStudentId;

    private string $schoolId;

    private string $sessionId;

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

        $this->studentId = (string) Str::uuid();
        $this->foreignStudentId = (string) Str::uuid();
        $this->schoolId = (string) Str::uuid();
        $this->sessionId = (string) Str::uuid();
        $this->aiCredential = str_repeat('J', 43);
        $this->cookie = 'opaque-identity-cookie-j';
        $this->expiresAt = now()->addMinutes(15)->utc()->format('Y-m-d\TH:i:s\Z');

        $this->witness = new SyntheticStudentTextJourneyRelay;
        $this->witness->authorizeActor($this->aiCredential, $this->studentId, $this->schoolId, consent: true);
        $this->witness->seedSession($this->sessionId, $this->studentId, $this->schoolId, 'sel-rev-1');
    }

    public function test_default_unavailable_relay_fails_closed_when_upstream_ai_is_unconfigured(): void
    {
        config(['student.ai_url' => null, 'student.ai_service_credential' => null]);
        $this->app->singleton(StudentTextJourneyRelayPort::class, UnavailableStudentTextJourneyRelay::class);

        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/turns', [
                'operation_id' => (string) Str::uuid(),
                'school_id' => $this->schoolId,
                'selection_revision' => 'sel-rev-1',
                'turn_sequence' => 1,
                'message_text' => 'Привет! Как решить уравнение x^2 - 5x + 6 = 0?',
                'expected_context_revision' => 1,
            ])
            ->assertStatus(503)
            ->assertJson([
                'state' => 'unavailable',
                'reason' => 'admitted_text_journey_deployment_unavailable',
            ]);
    }

    public function test_end_to_end_student_turn_submission_idempotent_retry_history_and_authority_guards(): void
    {
        $this->app->instance(StudentTextJourneyRelayPort::class, $this->witness);

        // Forged authority keys in body are rejected with 422 before hitting owner
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/turns', [
                'operation_id' => (string) Str::uuid(),
                'school_id' => $this->schoolId,
                'selection_revision' => 'sel-rev-1',
                'turn_sequence' => 1,
                'message_text' => 'Попытка подменить deployment_id',
                'deployment_id' => 'forged-deployment',
            ])
            ->assertStatus(422)
            ->assertJson(['state' => 'denied', 'reason' => 'forged_authority_rejected']);

        $op1 = (string) Str::uuid();
        $turn1 = $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/turns', [
                'operation_id' => $op1,
                'school_id' => $this->schoolId,
                'selection_revision' => 'sel-rev-1',
                'turn_sequence' => 1,
                'message_text' => 'Как разложить x^2 - 5x + 6 на множители?',
                'expected_context_revision' => 1,
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'turn_completed',
                'session_id' => $this->sessionId,
                'operation_id' => $op1,
                'turn_sequence' => 1,
                'replayed' => false,
                'witness' => SyntheticStudentTextJourneyRelay::WITNESS_KIND,
            ]);

        // Idempotent retry of same operation_id + payload returns replayed=true without duplicate turn
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/turns', [
                'operation_id' => $op1,
                'school_id' => $this->schoolId,
                'selection_revision' => 'sel-rev-1',
                'turn_sequence' => 1,
                'message_text' => 'Как разложить x^2 - 5x + 6 на множители?',
                'expected_context_revision' => 1,
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'turn_completed',
                'operation_id' => $op1,
                'turn_sequence' => 1,
                'replayed' => true,
            ]);

        // Reusing same operation_id with different message_text conflicts with 409
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/turns', [
                'operation_id' => $op1,
                'school_id' => $this->schoolId,
                'selection_revision' => 'sel-rev-1',
                'turn_sequence' => 1,
                'message_text' => 'Другой текст с тем же operation_id',
                'expected_context_revision' => 1,
            ])
            ->assertStatus(409)
            ->assertJson(['state' => 'conflict', 'reason' => 'operation_digest_mismatch']);

        // Turn status reconciliation endpoint returns the completed turn receipt
        $this->withAiSession()
            ->getJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/turns/'.$op1)
            ->assertOk()
            ->assertJson([
                'state' => 'turn_completed',
                'operation_id' => $op1,
                'reply_message_ref' => $turn1->json('reply_message_ref'),
            ]);

        // Submit Turn 2 and verify full and incremental history
        $op2 = (string) Str::uuid();
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/turns', [
                'operation_id' => $op2,
                'school_id' => $this->schoolId,
                'selection_revision' => 'sel-rev-1',
                'turn_sequence' => 2,
                'message_text' => 'Корни 2 и 3, значит (x - 2)(x - 3)?',
                'expected_context_revision' => 1,
            ])
            ->assertOk();

        $this->withAiSession()
            ->getJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/turns')
            ->assertOk()
            ->assertJson([
                'state' => 'ready',
                'session_id' => $this->sessionId,
                'turn_count' => 2,
            ]);

        $this->withAiSession()
            ->getJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/turns?after_turn=1')
            ->assertOk()
            ->assertJson([
                'state' => 'ready',
                'turn_count' => 1,
                'turns' => [
                    ['turn_sequence' => 2, 'operation_id' => $op2],
                ],
            ]);
    }

    private function withAiSession(): self
    {
        return $this->withSession([
            'identity_proof' => [
                'audience' => 'ai',
                'credential' => $this->aiCredential,
                'expires_at' => $this->expiresAt,
                'cookie_hash' => hash('sha256', $this->cookie),
            ],
        ])->withUnencryptedCookie('identity_session', $this->cookie);
    }
}
