<?php

declare(strict_types=1);

namespace Tests\Component;

use App\Workspace\StudentAssistedProcessRelayPort;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Tests\Fixtures\SyntheticStudentAssistedProcessRelay;

require_once dirname(__DIR__).'/Fixtures/SyntheticStudentAssistedProcessRelay.php';

/**
 * I34/I45 Student BFF package-assisted school process proposals, non-confirmable diagnostic previews,
 * H07 grade-inference rejection, and idempotent confirmed action handoff.
 */
final class SchoolProcessAssistedJourneyTest extends ServiceTestCase
{
    private SyntheticStudentAssistedProcessRelay $witness;

    private string $staffId;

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

        $this->staffId = (string) Str::uuid();
        $this->schoolId = (string) Str::uuid();
        $this->processId = (string) Str::uuid();
        $this->aiCredential = str_repeat('S', 43);
        $this->cookie = 'opaque-identity-cookie-p10-school';
        $this->expiresAt = now()->addMinutes(15)->utc()->format('Y-m-d\TH:i:s\Z');

        $this->witness = new SyntheticStudentAssistedProcessRelay;
        $this->witness->authorizeActor(
            credential: $this->aiCredential,
            actorId: $this->staffId,
            schoolId: $this->schoolId,
            audience: 'school_staff',
            studentIds: [],
            consent: true,
            confirmable: false,
            holdActive: true,
        );
        $this->witness->seedProcess(
            processId: $this->processId,
            schoolId: $this->schoolId,
            processKind: 'parent_meeting_agenda',
            factRevision: 'rev-school-1',
            facts: [
                'class_label' => '8Б',
                'agenda_draft' => 'Итоги успеваемости и расписание консультаций',
            ],
        );
    }

    public function test_school_assisted_process_enforces_nonconfirmable_preview_under_hold_and_rejects_forged_authority_or_grade_inference(): void
    {
        $this->app->instance(StudentAssistedProcessRelayPort::class, $this->witness);

        // Diagnostic preview under hold returns confirmable=false
        $this->withAiSession()
            ->getJson('/student-api/v1/assisted-processes/'.$this->processId.'?'.http_build_query([
                'school_id' => $this->schoolId,
                'process_kind' => 'parent_meeting_agenda',
                'audience' => 'school_staff',
            ]))
            ->assertOk()
            ->assertJson([
                'state' => 'ready',
                'process_id' => $this->processId,
                'confirmable' => false,
                'hold_active' => true,
            ]);

        // Attempting to confirm while non-confirmable/held fails with 409
        $this->withAiSession()
            ->postJson('/student-api/v1/assisted-processes/'.$this->processId.'/actions', [
                'operation_id' => (string) Str::uuid(),
                'school_id' => $this->schoolId,
                'process_kind' => 'parent_meeting_agenda',
                'audience' => 'school_staff',
                'action_id' => 'act-agenda-1',
                'fact_revision' => 'rev-school-1',
                'proposal_digest' => 'sha256:agenda-1',
                'action_payload' => ['publish_agenda' => true],
            ])
            ->assertStatus(409)
            ->assertJson([
                'state' => 'nonconfirmable_preview',
                'reason' => 'diagnostic_preview_or_hold_active',
            ]);

        // Forged authority or H07 grade inference keys in action_payload are rejected with 422 before hitting owner
        $this->withAiSession()
            ->postJson('/student-api/v1/assisted-processes/'.$this->processId.'/actions', [
                'operation_id' => (string) Str::uuid(),
                'school_id' => $this->schoolId,
                'process_kind' => 'parent_meeting_agenda',
                'audience' => 'school_staff',
                'action_id' => 'act-agenda-bad',
                'fact_revision' => 'rev-school-1',
                'proposal_digest' => 'sha256:agenda-bad',
                'action_payload' => ['infer_official_grade' => true],
            ])
            ->assertStatus(422)
            ->assertJson([
                'state' => 'denied',
                'reason' => 'forged_authority_or_grade_inference_rejected',
            ]);

        // Release hold -> action confirmation succeeds and preserves official_grade_inferred=false
        $this->witness->authorizeActor(
            credential: $this->aiCredential,
            actorId: $this->staffId,
            schoolId: $this->schoolId,
            audience: 'school_staff',
            studentIds: [],
            consent: true,
            confirmable: true,
            holdActive: false,
        );

        $opId = (string) Str::uuid();
        $this->withAiSession()
            ->postJson('/student-api/v1/assisted-processes/'.$this->processId.'/actions', [
                'operation_id' => $opId,
                'school_id' => $this->schoolId,
                'process_kind' => 'parent_meeting_agenda',
                'audience' => 'school_staff',
                'action_id' => 'act-agenda-1',
                'fact_revision' => 'rev-school-1',
                'proposal_digest' => 'sha256:agenda-1',
                'action_payload' => ['publish_agenda' => true],
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'action_confirmed',
                'process_id' => $this->processId,
                'operation_id' => $opId,
                'official_grade_inferred' => false,
                'replayed' => false,
                'witness' => SyntheticStudentAssistedProcessRelay::WITNESS_KIND,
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
