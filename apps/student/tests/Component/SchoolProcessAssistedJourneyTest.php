<?php

declare(strict_types=1);

namespace Tests\Component;

use App\Workspace\AssistedProcessPayloadPolicy;
use App\Workspace\StudentAssistedProcessRelayPort;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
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

    #[DataProvider('rejectedActionPayloads')]
    public function test_rejected_payloads_never_reach_assisted_process_relay(
        array $payload,
        string $state,
        string $reason,
        array $envelope = [],
    ): void {
        $this->app->instance(StudentAssistedProcessRelayPort::class, $this->witness);

        $this->withAiSession()
            ->postJson('/student-api/v1/assisted-processes/'.$this->processId.'/actions', [
                ...$this->actionRequest($payload),
                ...$envelope,
            ])
            ->assertStatus(422)
            ->assertExactJson(['state' => $state, 'reason' => $reason]);

        self::assertSame(0, $this->witness->confirmCalls);
    }

    public static function rejectedActionPayloads(): iterable
    {
        $forged = 'forged_authority_or_grade_inference_rejected';
        $field = 'disallowed_action_payload_field';
        $complexity = 'action_payload_complexity_exceeded';

        yield 'nested grade inference' => [['nested' => ['infer_official_grade' => true]], 'denied', $forged];
        yield 'deep role' => [['deep' => ['a' => ['role' => 'admin']]], 'denied', $forged];
        yield 'authority in a list' => [['agenda_items' => [['teacher_id' => 'forged']]], 'denied', $forged];
        yield 'unknown field' => [['extra_field' => 1], 'invalid_input', $field];
        yield 'wrong boolean type' => [['publish_agenda' => 'yes'], 'invalid_input', $field];
        yield 'associative agenda items' => [['agenda_items' => ['first' => 'Consultation']], 'invalid_input', $field];
        yield 'agenda items object with a numeric key' => [['agenda_items' => (object) ['0' => 'Consultation']], 'invalid_input', $field];
        yield 'agenda items empty object' => [['agenda_items' => (object) []], 'invalid_input', $field];
        yield 'too many agenda items' => [['agenda_items' => array_fill(0, 21, 'Topic')], 'invalid_input', $field];
        yield 'oversized agenda item' => [['agenda_items' => [str_repeat('a', 201)]], 'invalid_input', $field];
        yield 'oversized note' => [['note' => str_repeat('a', 501)], 'invalid_input', $field];
        yield 'unknown kind' => [[], 'invalid_input', 'unsupported_process_kind', ['process_kind' => 'unknown']];
        yield 'wrong audience' => [[], 'invalid_input', 'unsupported_process_kind', ['audience' => 'student']];
        yield 'too deep' => [['a' => ['b' => ['c' => ['d' => ['e' => true]]]]], 'invalid_input', $complexity];
        yield 'too many nodes' => [['agenda_items' => array_fill(0, 64, 'Topic')], 'invalid_input', $complexity];
        yield 'string byte limit' => [['note' => str_repeat('я', 501)], 'invalid_input', 'invalid_action_payload_string'];
        yield 'embedded NUL' => [['note' => "first\0second"], 'invalid_input', 'invalid_action_payload_string'];
        yield 'leading NUL' => [['note' => "\0Consultation"], 'invalid_input', 'invalid_action_payload_string'];
        yield 'trailing NUL' => [['agenda_items' => ["Consultation\0"]], 'invalid_input', 'invalid_action_payload_string'];
    }

    public function test_action_payload_order_is_canonical_for_relay_and_replay(): void
    {
        $this->app->instance(StudentAssistedProcessRelayPort::class, $this->witness);
        $this->witness->authorizeActor($this->aiCredential, $this->staffId, $this->schoolId, 'school_staff');
        $canonical = ['publish_agenda' => true, 'note' => null, 'agenda_items' => ['Consultation', 'Schedule']];
        $action = $this->actionRequest([
            'agenda_items' => [' Consultation ', 'Schedule'],
            'note' => ' ',
            'publish_agenda' => true,
        ]);
        $url = '/student-api/v1/assisted-processes/'.$this->processId.'/actions';

        $this->withAiSession()->postJson($url, $action)
            ->assertOk()
            ->assertJson(['state' => 'action_confirmed', 'replayed' => false]);
        self::assertSame($canonical, $this->witness->lastActionPayload);

        $action['action_payload'] = $canonical;
        $this->withAiSession()->postJson($url, $action)
            ->assertOk()
            ->assertJson(['state' => 'action_confirmed', 'replayed' => true]);
        self::assertSame(2, $this->witness->confirmCalls);
    }

    public function test_form_note_with_a_leading_nul_is_rejected_before_relay(): void
    {
        $this->app->instance(StudentAssistedProcessRelayPort::class, $this->witness);

        $this->postActionForm(['note' => "\0Consultation"])
            ->assertStatus(422)
            ->assertExactJson(['state' => 'invalid_input', 'reason' => 'invalid_action_payload_string']);

        self::assertSame(0, $this->witness->confirmCalls);
    }

    public function test_valid_form_payload_is_normalized_for_relay(): void
    {
        $this->app->instance(StudentAssistedProcessRelayPort::class, $this->witness);
        $this->witness->authorizeActor($this->aiCredential, $this->staffId, $this->schoolId, 'school_staff');

        $this->postActionForm(['note' => ' Consultation '])
            ->assertOk()
            ->assertJson(['state' => 'action_confirmed']);

        self::assertSame(['note' => 'Consultation'], $this->witness->lastActionPayload);
    }

    public function test_payload_policy_rejects_invalid_utf8(): void
    {
        $result = (new AssistedProcessPayloadPolicy)->validateActionPayload(
            'parent_meeting_agenda',
            'school_staff',
            ['note' => "\xC3\x28"],
        );

        self::assertSame([
            'ok' => false,
            'state' => 'invalid_input',
            'status' => 422,
            'reason' => 'invalid_action_payload_string',
        ], $result);
    }

    public function test_identity_validation_cannot_be_disabled_in_production(): void
    {
        $this->app->instance(StudentAssistedProcessRelayPort::class, $this->witness);
        Http::fake();
        $environment = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->withAiSession()
                ->postJson('/student-api/v1/assisted-processes/'.$this->processId.'/actions', $this->actionRequest([]))
                ->assertStatus(503)
                ->assertExactJson(['state' => 'unavailable', 'reason' => 'identity_validation_required'])
                ->assertSessionMissing('identity_proof')
                ->assertSessionMissing('workspace_custody');
        } finally {
            $this->app['env'] = $environment;
        }

        Http::assertNothingSent();
        self::assertSame(0, $this->witness->confirmCalls);
    }

    private function actionRequest(array $payload): array
    {
        return [
            'operation_id' => (string) Str::uuid(),
            'school_id' => $this->schoolId,
            'process_kind' => 'parent_meeting_agenda',
            'audience' => 'school_staff',
            'action_id' => 'act-agenda-1',
            'fact_revision' => 'rev-school-1',
            'proposal_digest' => 'sha256:agenda-1',
            'action_payload' => $payload,
        ];
    }

    private function postActionForm(array $payload): TestResponse
    {
        $action = $this->actionRequest($payload);

        return $this->withAiSession()->call(
            'POST',
            '/student-api/v1/assisted-processes/'.$this->processId.'/actions',
            parameters: $action,
            cookies: $this->prepareCookiesForRequest(),
            server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded; charset=UTF-8'],
            content: http_build_query($action),
        );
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
            'workspace_custody' => ['session_id' => $this->processId],
        ])->withUnencryptedCookie('identity_session', $this->cookie);
    }
}
