<?php

declare(strict_types=1);

namespace Tests\Component;

use App\Workspace\StudentVoiceContinuityRelayPort;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Tests\Fixtures\SyntheticStudentVoiceContinuityRelay;

require_once dirname(__DIR__).'/Fixtures/SyntheticStudentVoiceContinuityRelay.php';

/**
 * I42 Student BFF live Loqum voice continuity, utterance dedup, interim rejection,
 * and planned-vs-heard separation under audience-bound 'ai' proof.
 */
final class LiveVoiceContinuityTest extends ServiceTestCase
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
            'student.voice_continuity_enabled' => false,
            'student.identity_url' => 'https://identity.test',
            'student.identity_service_credential' => 'fixture-identity-secret',
            'student.ai_url' => 'https://ai.test',
            'student.ai_service_credential' => 'fixture-ai-secret',
        ]);

        $this->studentId = (string) Str::uuid();
        $this->schoolId = (string) Str::uuid();
        $this->sessionId = (string) Str::uuid();
        $this->aiCredential = str_repeat('V', 43);
        $this->cookie = 'opaque-identity-cookie-v';
        $this->expiresAt = now()->addMinutes(15)->utc()->format('Y-m-d\TH:i:s\Z');

        $this->witness = new SyntheticStudentVoiceContinuityRelay;
        $this->witness->authorizeActor($this->aiCredential, $this->studentId, $this->schoolId, personalConsent: true, voiceConsent: true);
        $this->witness->seedSession($this->sessionId, $this->studentId, $this->schoolId);
    }

    public function test_default_unconfigured_voice_relay_fails_closed_with_503(): void
    {
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/voice/utterances', [
                'operation_id' => (string) Str::uuid(),
                'school_id' => $this->schoolId,
                'input_key' => 'in-1',
                'input_item_id' => 'item-1',
                'audio_hash' => 'sha-256:'.str_repeat('a', 64),
                'final_segments' => [['segment_id' => 's1', 'text' => 'Привет']],
            ])
            ->assertStatus(503)
            ->assertJson([
                'state' => 'unavailable',
                'reason' => 'admitted_voice_continuity_deployment_unavailable',
            ]);
    }

    public function test_live_voice_utterance_submission_reconnect_dedup_interim_rejection_and_forged_heard_text_guard(): void
    {
        $this->app->instance(StudentVoiceContinuityRelayPort::class, $this->witness);
        $audioHash = 'sha-256:'.str_repeat('b', 64);

        // Forged authority or client-claimed heard_text is rejected with 422
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/voice/utterances', [
                'operation_id' => (string) Str::uuid(),
                'school_id' => $this->schoolId,
                'input_key' => 'in-1',
                'input_item_id' => 'item-1',
                'audio_hash' => $audioHash,
                'final_segments' => [['segment_id' => 's1', 'text' => 'Привет']],
                'heard_text' => 'forged-heard',
            ])
            ->assertStatus(422)
            ->assertJson([
                'state' => 'denied',
                'reason' => 'forged_authority_rejected',
            ]);

        // Interim voice segment cannot create a Turn
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/voice/utterances', [
                'operation_id' => (string) Str::uuid(),
                'school_id' => $this->schoolId,
                'input_key' => 'in-1',
                'input_item_id' => 'item-1',
                'audio_hash' => $audioHash,
                'final_segments' => [['segment_id' => 's1', 'text' => 'Частичный']],
                'is_interim' => true,
            ])
            ->assertStatus(422)
            ->assertJson([
                'reason' => 'interim_voice_segment_cannot_create_turn',
            ]);

        // Valid finalized utterance creates one Turn and keeps heard_text strictly null
        $opId = (string) Str::uuid();
        $res = $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/voice/utterances', [
                'operation_id' => $opId,
                'school_id' => $this->schoolId,
                'input_key' => 'in-1',
                'input_item_id' => 'item-1',
                'audio_hash' => $audioHash,
                'final_segments' => [
                    ['segment_id' => 's1', 'text' => 'да'],
                    ['segment_id' => 's2', 'text' => 'да'],
                ],
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'voice_turn_completed',
                'student_transcript' => 'да да',
                'heard_text' => null,
                'heard_certainty' => 'unknown',
                'replayed' => false,
                'witness' => SyntheticStudentVoiceContinuityRelay::WITNESS_KIND,
            ]);

        $utteranceId = $res->json('utterance_id');
        $turnId = $res->json('turn_id');

        // Reconnect retry with same input_key returns same utterance_id and turn_id
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/voice/utterances', [
                'operation_id' => (string) Str::uuid(),
                'school_id' => $this->schoolId,
                'input_key' => 'in-1',
                'input_item_id' => 'item-1',
                'audio_hash' => $audioHash,
                'final_segments' => [
                    ['segment_id' => 's1', 'text' => 'да'],
                    ['segment_id' => 's2', 'text' => 'да'],
                ],
            ])
            ->assertOk()
            ->assertJson([
                'utterance_id' => $utteranceId,
                'turn_id' => $turnId,
                'replayed' => true,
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
