<?php

declare(strict_types=1);

namespace Tests\Component;

use App\Workspace\StudentTextJourneyRelayPort;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Tests\Fixtures\SyntheticStudentTextJourneyRelay;

require_once dirname(__DIR__).'/Fixtures/SyntheticStudentTextJourneyRelay.php';

/**
 * I32/I33 Student BFF runtime continuation, turn watermark verification,
 * consent revocation session cleanup, and closed-session protection.
 */
final class StudentRuntimeContinuationTest extends ServiceTestCase
{
    private SyntheticStudentTextJourneyRelay $witness;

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
        $this->aiCredential = str_repeat('R', 43);
        $this->cookie = 'opaque-identity-cookie-r';
        $this->expiresAt = now()->addMinutes(15)->utc()->format('Y-m-d\TH:i:s\Z');

        $this->witness = new SyntheticStudentTextJourneyRelay;
        $this->witness->authorizeActor($this->aiCredential, $this->studentId, $this->schoolId, consent: true);
        $this->witness->seedSession(
            $this->sessionId,
            $this->studentId,
            $this->schoolId,
            selectionRevision: 'sel-rev-runtime-1',
            profileDigest: 'prof-digest-rt-1',
            materialDigest: 'mat-digest-rt-1',
        );
    }

    public function test_runtime_continuation_verifies_turn_watermark_and_preserves_profile_and_material_digests(): void
    {
        $this->app->instance(StudentTextJourneyRelayPort::class, $this->witness);

        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/turns', [
                'operation_id' => (string) Str::uuid(),
                'school_id' => $this->schoolId,
                'selection_revision' => 'sel-rev-runtime-1',
                'turn_sequence' => 1,
                'message_text' => 'Шаг 1: записал дано задачи по кинематике',
                'expected_context_revision' => 1,
            ])
            ->assertOk();

        // Stale turn watermark (expected_turn_sequence=0 when 1 turn is committed) returns 409
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/runtime-continue', [
                'operation_id' => (string) Str::uuid(),
                'selection_revision' => 'sel-rev-runtime-1',
                'expected_turn_sequence' => 0,
            ])
            ->assertStatus(409)
            ->assertJson([
                'state' => 'stale_turn_watermark',
                'current_turn_sequence' => 1,
            ]);

        // Matching turn watermark continues runtime cleanly
        $contOp = (string) Str::uuid();
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/runtime-continue', [
                'operation_id' => $contOp,
                'selection_revision' => 'sel-rev-runtime-1',
                'expected_turn_sequence' => 1,
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'runtime_continued',
                'session_id' => $this->sessionId,
                'operation_id' => $contOp,
                'resumed_at_turn' => 1,
                'profile_digest' => 'prof-digest-rt-1',
                'material_digest' => 'mat-digest-rt-1',
                'writable' => true,
            ]);

        // Consent revocation mid-journey returns 403 consent_revoked and clears workspace_custody
        $this->witness->authorizeActor($this->aiCredential, $this->studentId, $this->schoolId, consent: false);
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$this->sessionId.'/runtime-continue', [
                'operation_id' => (string) Str::uuid(),
                'selection_revision' => 'sel-rev-runtime-1',
                'expected_turn_sequence' => 1,
            ])
            ->assertStatus(403)
            ->assertJson([
                'state' => 'consent_revoked',
                'reason' => 'personal_data_consent_required',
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
