<?php

declare(strict_types=1);

namespace Tests\Component;

use App\Workspace\StudentAssistedProcessRelayPort;
use App\Workspace\UnavailableStudentAssistedProcessRelay;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Tests\Fixtures\SyntheticStudentAssistedProcessRelay;

require_once dirname(__DIR__).'/Fixtures/SyntheticStudentAssistedProcessRelay.php';

/**
 * I45 Student BFF package-assisted parent process proposals, explanations, confirmed actions,
 * data minimization, and guardian/consent revocation enforcement.
 */
final class ParentAssistedJourneyTest extends ServiceTestCase
{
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
