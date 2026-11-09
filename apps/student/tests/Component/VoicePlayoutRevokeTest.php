<?php

declare(strict_types=1);

namespace Tests\Component;

use App\Workspace\StudentVoiceContinuityRelayPort;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Tests\Fixtures\SyntheticStudentVoiceContinuityRelay;

require_once dirname(__DIR__).'/Fixtures/SyntheticStudentVoiceContinuityRelay.php';

/**
 * I42 Student BFF voice playout portion testimony, barge-in interruption,
 * and consent/source revoke while preserving text fallback.
 */
final class VoicePlayoutRevokeTest extends ServiceTestCase
{
    private SyntheticStudentVoiceContinuityRelay $witness;

    private string $studentId;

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
        $this->schoolId = (string) Str::uuid();
        $this->sessionId = (string) Str::uuid();
        $this->aiCredential = str_repeat('W', 43);
        $this->cookie = 'opaque-identity-cookie-w';
        $this->expiresAt = now()->addMinutes(15)->utc()->format('Y-m-d\TH:i:s\Z');

        $this->witness = new SyntheticStudentVoiceContinuityRelay;
        $this->witness->authorizeActor($this->aiCredential, $this->studentId, $this->schoolId, personalConsent: true, voiceConsent: true);
        $this->witness->seedSession($this->sessionId, $this->studentId, $this->schoolId);
    }

    public function test_voice_playout_interruption_revoke_and_voice_consent_withdrawal(): void
    {
        $this->app->instance(StudentVoiceContinuityRelayPort::class, $this->witness);

        $sub = $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/voice/utterances', [
                'operation_id' => (string) Str::uuid(),
                'school_id' => $this->schoolId,
                'input_key' => 'in-rev-1',
                'input_item_id' => 'item-rev-1',
                'audio_hash' => 'sha-256:'.str_repeat('c', 64),
                'final_segments' => [['segment_id' => 's1', 'text' => 'Объясни второй закон Ньютона']],
            ])
            ->assertOk();

        $utteranceId = $sub->json('utterance_id');
        $bindingKey = $sub->json('binding_key');

        // Report barge-in interruption with explicit attested portions; heard_text stays null
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/voice/playout', [
                'operation_id' => (string) Str::uuid(),
                'school_id' => $this->schoolId,
                'utterance_id' => $utteranceId,
                'binding_key' => $bindingKey,
                'receipt_key' => 'rcpt-int-1',
                'kind' => 'interrupted',
                'portions' => [['start' => 100, 'end' => 350]],
                'interrupted_at_ms' => 500,
                'generation_epoch' => 1,
                'closure_revision' => 0,
                'revision' => 1,
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'playout_interrupted',
                'heard_text' => null,
                'heard_certainty' => 'unknown',
                'interrupted_at_ms' => 500,
            ]);

        // Revoke voice continuity on source_revoked; text fallback remains available
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/voice/revoke', [
                'operation_id' => (string) Str::uuid(),
                'school_id' => $this->schoolId,
                'target_key' => 'in-rev-1',
                'reason' => 'source_revoked',
                'expected_revision' => 0,
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'voice_continuity_revoked',
                'closure_revision' => 1,
                'suppressed_tail' => true,
                'text_fallback_retained' => true,
                'heard_text' => null,
            ]);

        // Transcript projection reflects conservative separation
        $this->withAiSession()
            ->getJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/voice/transcript')
            ->assertOk()
            ->assertJson([
                'state' => 'ready',
                'heard_text' => null,
                'heard_certainty' => 'unknown',
            ]);

        // Withdrawing voice consent blocks new voice utterance while preserving text fallback flag
        $this->witness->authorizeActor($this->aiCredential, $this->studentId, $this->schoolId, personalConsent: true, voiceConsent: false);
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/voice/utterances', [
                'operation_id' => (string) Str::uuid(),
                'school_id' => $this->schoolId,
                'input_key' => 'in-rev-2',
                'input_item_id' => 'item-rev-2',
                'audio_hash' => 'sha-256:'.str_repeat('d', 64),
                'final_segments' => [['segment_id' => 's1', 'text' => 'Ещё вопрос']],
            ])
            ->assertStatus(403)
            ->assertJson([
                'state' => 'consent_revoked',
                'reason' => 'voice_processing_consent_required',
                'text_fallback_available' => true,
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
