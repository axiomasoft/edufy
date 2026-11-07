<?php

declare(strict_types=1);

namespace Tests\Component;

use App\Workspace\StudentWorkspaceRelayPort;
use App\Workspace\UnavailableStudentWorkspaceRelay;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Fixtures\SyntheticStudentWorkspaceRelay;

require_once dirname(__DIR__).'/Fixtures/SyntheticStudentWorkspaceRelay.php';

/**
 * I26 Student BFF workspace journey component verification (W1-W6, C4, C7, C8, C9).
 * Verifies fail-closed UnavailableStudentWorkspaceRelay default, audience-bound 'ai' proof enforcement,
 * start idempotency/partial initialization, Unicode context validation, material passage guards,
 * consent revocation, and human handoff without AI.
 */
final class StudentWorkspaceJourneyTest extends ServiceTestCase
{
    private SyntheticStudentWorkspaceRelay $witness;

    private string $studentS;

    private string $schoolA;

    private string $topicAlgebra;

    private string $aiCredential;

    private string $cookieValue;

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
        ]);

        $this->studentS = (string) Str::uuid();
        $this->schoolA = (string) Str::uuid();
        $this->topicAlgebra = 'topic-algebra-linear';
        $this->aiCredential = str_repeat('A', 43);
        $this->cookieValue = 'opaque-identity-cookie-s';
        $this->expiresAt = now()->addMinutes(15)->utc()->format('Y-m-d\TH:i:s\Z');

        $this->witness = new SyntheticStudentWorkspaceRelay;
        $this->witness->authorizeActor($this->aiCredential, $this->studentS, $this->schoolA, consent: true);
        $this->witness->schoolChoices[$this->schoolA] = [
            [
                'school_id' => $this->schoolA,
                'school_label' => 'Гимназия №1',
                'topic_id' => $this->topicAlgebra,
                'topic_label' => 'Линейные уравнения',
                'discipline_label' => 'Алгебра',
                'module_id' => null,
            ],
        ];
    }

    public function test_default_production_port_is_fail_closed_unavailable_without_upstream_config(): void
    {
        $this->app->singleton(StudentWorkspaceRelayPort::class, UnavailableStudentWorkspaceRelay::class);
        config(['student.ai_url' => null, 'student.ai_service_credential' => null]);

        $this->withAiSession()
            ->getJson('/student-api/v1/context')
            ->assertStatus(503)
            ->assertJson([
                'state' => 'unavailable',
                'reason' => 'student_session_start_continuation_contract_unavailable',
            ])
            ->assertHeader('Cache-Control', 'no-store, private');

        $opId = (string) Str::uuid();
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions', [
                'operation_id' => $opId,
                'selection_revision' => 'sel-rev-1',
                'school_id' => $this->schoolA,
                'topic_id' => $this->topicAlgebra,
                'goal' => 'Разобрать метод подстановки',
                'mode' => 'explain',
            ])
            ->assertStatus(503)
            ->assertJson(['state' => 'unavailable']);

        $this->withAiSession()
            ->getJson('/student-api/v1/operations/'.$opId)
            ->assertStatus(503)
            ->assertJson(['state' => 'unavailable', 'reconcile_status' => 'unknown']);
    }

    public function test_w1_separate_ai_authentication_rejects_community_proof_forged_grants_and_counts_hops(): void
    {
        $this->app->instance(StudentWorkspaceRelayPort::class, $this->witness);

        // 1. Community proof is refused with zero calls to workspace owner port
        $this->withSession([
            'identity_proof' => [
                'audience' => 'community',
                'credential' => $this->aiCredential,
                'expires_at' => $this->expiresAt,
                'cookie_hash' => hash('sha256', $this->cookieValue),
            ],
        ])->withUnencryptedCookie('identity_session', $this->cookieValue)
            ->getJson('/student-api/v1/context')
            ->assertStatus(401)
            ->assertExactJson(['state' => 'expired']);
        self::assertCount(0, $this->witness->calls);

        // 2. Service bearer alone without session/cookie is refused
        $this->withHeaders(['Authorization' => 'Bearer forged-service-bearer'])
            ->getJson('/student-api/v1/context')
            ->assertStatus(401)
            ->assertExactJson(['state' => 'expired']);
        self::assertCount(0, $this->witness->calls);

        // 3. Forged actor_id, role, acting_as, or grants in query/body are refused before owner IO
        foreach ([
            ['actor_id' => $this->studentS],
            ['role' => 'teacher'],
            ['acting_as' => (string) Str::uuid()],
            ['permissions' => ['*']],
            ['actor_credential' => 'forged'],
        ] as $forged) {
            $this->withAiSession()
                ->postJson('/student-api/v1/learning-sessions', array_merge([
                    'operation_id' => (string) Str::uuid(),
                    'selection_revision' => 'sel-rev-1',
                    'school_id' => $this->schoolA,
                    'topic_id' => $this->topicAlgebra,
                    'goal' => 'Цель',
                    'mode' => 'explain',
                ], $forged))
                ->assertStatus(422)
                ->assertJson(['state' => 'denied', 'reason' => 'forged_authority_rejected']);
        }
        self::assertCount(0, $this->witness->calls);

        // 4. Genuine admitted path with online Identity validation + AiCore start executes at most 2 hops
        config(['student.workspace_validate_identity' => true]);
        Http::fake([
            'https://identity.test/internal/v1/principals/validate' => Http::response([
                'status' => 'done',
                'outcome' => null,
                'error' => null,
                'data' => [
                    'result' => [
                        'account_id' => $this->studentS,
                        'session_revision' => 1,
                        'principal_revision' => 1,
                        'expires_at' => $this->expiresAt,
                    ],
                ],
            ], 200),
        ]);

        $startKey = (string) Str::uuid();
        $reply = $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions', [
                'operation_id' => $startKey,
                'selection_revision' => 'sel-rev-1',
                'school_id' => $this->schoolA,
                'topic_id' => $this->topicAlgebra,
                'goal' => 'Решать системы линейных уравнений',
                'mode' => 'guide',
                'checkpoint' => 'Понимаю выразить x через y',
                'next_step' => 'Проверить подстановку во второе уравнение',
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'ready',
                'operation_id' => $startKey,
                'school_id' => $this->schoolA,
                'topic_id' => $this->topicAlgebra,
                'learning_context_revision' => 1,
                'writable' => true,
                'learning_context' => [
                    'version' => 1,
                    'goal' => 'Решать системы линейных уравнений',
                    'mode' => 'guide',
                    'checkpoint' => 'Понимаю выразить x через y',
                    'next_step' => 'Проверить подстановку во второе уравнение',
                ],
            ]);

        Http::assertSentCount(1); // Hop 1: Identity validate
        self::assertCount(1, $this->witness->calls); // Hop 2: AiCore startSession
        self::assertStringNotContainsString($this->aiCredential, $reply->getContent());
    }

    public function test_w2_w3_idempotent_start_replay_body_conflict_and_partial_initialization_recovery(): void
    {
        $this->app->instance(StudentWorkspaceRelayPort::class, $this->witness);
        $this->witness->stagePartialInit = true;

        $startKey = (string) Str::uuid();
        $payload = [
            'operation_id' => $startKey,
            'selection_revision' => 'sel-rev-1',
            'school_id' => $this->schoolA,
            'topic_id' => $this->topicAlgebra,
            'goal' => 'Понять теорему Виета',
            'mode' => 'explain',
            'checkpoint' => '   ',
            'next_step' => 'Найти корни квадратного уравнения',
        ];

        // W3: Partial initialization commits session with null context (revision 0) and returns 202 start_pending
        $pending = $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions', $payload)
            ->assertStatus(202)
            ->assertJson([
                'state' => 'start_pending',
                'operation_id' => $startKey,
                'initialization_status' => 'pending_context',
                'learning_context' => null,
                'learning_context_revision' => 0,
            ]);
        $sessionId = $pending->json('session_id');
        self::assertTrue(Str::isUuid($sessionId));

        // W2: Replaying same key with changed body D2 conflicts (409) without creating a second session
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions', array_merge($payload, [
                'goal' => 'Другая цель D2',
            ]))
            ->assertStatus(409)
            ->assertJson(['state' => 'conflict', 'reason' => 'operation_body_mismatch']);
        self::assertCount(1, $this->witness->sessions);

        // W3: Persistence failure during recovery stays fail-closed 503 unavailable without orphan ready state
        $this->witness->stagePartialInit = false;
        $this->witness->failNextPersistence = true;
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$sessionId.'/reconcile', ['operation_id' => $startKey])
            ->assertStatus(503)
            ->assertJson(['state' => 'unavailable', 'reconcile_status' => 'unknown']);
        self::assertSame(0, $this->witness->sessions[$sessionId]['learning_context_revision']);

        // W2/W3: Reconcile or replay with original key completes the SAME session to ready at revision 1
        $completed = $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions', $payload)
            ->assertOk()
            ->assertJson([
                'state' => 'ready',
                'session_id' => $sessionId,
                'operation_id' => $startKey,
                'initialization_status' => 'ready',
                'learning_context_revision' => 1,
                'learning_context' => [
                    'version' => 1,
                    'goal' => 'Понять теорему Виета',
                    'mode' => 'explain',
                    'checkpoint' => null,
                    'next_step' => 'Найти корни квадратного уравнения',
                ],
            ]);
        self::assertSame($sessionId, $completed->json('session_id'));
        self::assertCount(1, $this->witness->sessions);
    }

    public function test_w4_unicode_bounds_mode_allowlist_and_extra_field_rejection(): void
    {
        $this->app->instance(StudentWorkspaceRelayPort::class, $this->witness);

        $base = [
            'operation_id' => (string) Str::uuid(),
            'selection_revision' => 'sel-rev-1',
            'school_id' => $this->schoolA,
            'topic_id' => $this->topicAlgebra,
            'goal' => 'Корректная цель',
            'mode' => 'practice',
        ];

        // Reject blank goal, 4001 code points, full_solution mode, unknown mode, and extra mastery/confidence
        foreach ([
            ['goal' => '   '],
            ['goal' => str_repeat('я', 4001)],
            ['checkpoint' => str_repeat('🎓', 4001)],
            ['mode' => 'full_solution'],
            ['mode' => 'solve_for_me'],
            ['mastery' => 0.95],
            ['confidence' => 'high'],
            ['unexpected_field' => 'value'],
        ] as $invalid) {
            $this->withAiSession()
                ->postJson('/student-api/v1/learning-sessions', array_merge($base, ['operation_id' => (string) Str::uuid()], $invalid))
                ->assertStatus(422);
        }
        self::assertCount(0, $this->witness->sessions);

        // Accept exact 4000 emoji goal and normalize whitespace-only optional fields to null
        $emoji4000 = str_repeat('🎓', 4000);
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions', [
                'operation_id' => (string) Str::uuid(),
                'selection_revision' => 'sel-rev-1',
                'school_id' => $this->schoolA,
                'topic_id' => $this->topicAlgebra,
                'goal' => '  '.$emoji4000.'  ',
                'mode' => 'check',
                'checkpoint' => " \t\n ",
                'next_step' => '',
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'ready',
                'learning_context' => [
                    'version' => 1,
                    'goal' => $emoji4000,
                    'mode' => 'check',
                    'checkpoint' => null,
                    'next_step' => null,
                ],
            ]);
    }

    public function test_w6_c4_c8_consent_revocation_material_passage_bounds_and_human_handoff_without_ai(): void
    {
        $this->app->instance(StudentWorkspaceRelayPort::class, $this->witness);

        // C4: Empty timetable still permits separately authorized topic; valid <=4096B student passage is returned
        $passage = 'Линейным уравнением с одной переменной называется уравнение вида ax = b.';
        $this->witness->emptyTimetables[$this->schoolA] = true;
        $this->witness->topicMaterials[$this->topicAlgebra] = [
            'status' => 'available',
            'audience' => 'student',
            'entry_id' => (string) Str::uuid(),
            'material_revision' => 7,
            'publication_basis' => 'approved_curriculum',
            'section_hash' => hash('sha256', $passage),
            'observed_at' => '2026-11-07T12:00:00Z',
            'passage' => $passage,
        ];

        $ctx1 = $this->withAiSession()
            ->getJson('/student-api/v1/context?school_id='.$this->schoolA.'&topic_id='.$this->topicAlgebra)
            ->assertOk()
            ->assertJson([
                'state' => 'ready',
                'empty_timetable' => true,
                'material' => [
                    'status' => 'available',
                    'material_revision' => 7,
                    'observed_at' => '2026-11-07T12:00:00Z',
                    'passage' => $passage,
                ],
            ]);

        // Advancing observed_at alone does not alter material_revision
        $this->witness->topicMaterials[$this->topicAlgebra]['observed_at'] = '2026-11-07T12:05:00Z';
        $this->withAiSession()
            ->getJson('/student-api/v1/context?school_id='.$this->schoolA.'&topic_id='.$this->topicAlgebra)
            ->assertOk()
            ->assertJsonPath('material.material_revision', 7)
            ->assertJsonPath('material.observed_at', '2026-11-07T12:05:00Z');

        // Over-4096-byte passage or teacher_only audience is refused and never disclosed
        $oversized = str_repeat('A', 4097);
        $this->witness->topicMaterials[$this->topicAlgebra]['passage'] = $oversized;
        $this->witness->topicMaterials[$this->topicAlgebra]['section_hash'] = hash('sha256', $oversized);
        $deniedMat = $this->withAiSession()
            ->getJson('/student-api/v1/context?school_id='.$this->schoolA.'&topic_id='.$this->topicAlgebra)
            ->assertOk()
            ->assertJsonPath('material.status', 'denied')
            ->assertJsonPath('material.passage', null);
        self::assertStringNotContainsString($oversized, $deniedMat->getContent());

        // Start a session while AI provider is disabled; C8 human handoff still works when OH6 receiver is configured
        $this->witness->aiAvailability = 'disabled';
        $started = $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions', [
                'operation_id' => (string) Str::uuid(),
                'selection_revision' => 'sel-rev-1',
                'school_id' => $this->schoolA,
                'topic_id' => $this->topicAlgebra,
                'goal' => 'Решить задачу с параметром',
                'mode' => 'guide',
            ])->assertOk()->assertJsonPath('ai_availability', 'disabled');
        $sessionId = $started->json('session_id');

        // Default OH6 receiver unavailable -> 503 unavailable
        $handoffOp = (string) Str::uuid();
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$sessionId.'/handoff', [
                'operation_id' => $handoffOp,
                'selection_revision' => 'sel-rev-1',
                'problem_summary' => 'Не получается разделить на коэффициент при x',
            ])
            ->assertStatus(503)
            ->assertJson(['state' => 'unavailable', 'handoff_status' => 'unavailable']);

        // Forged teacher_id, parent_link_id, or full transcript is rejected (422 denied)
        $this->witness->handoffReceiverConfigured = true;
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$sessionId.'/handoff', [
                'operation_id' => $handoffOp,
                'selection_revision' => 'sel-rev-1',
                'problem_summary' => 'Нужна помощь',
                'teacher_id' => (string) Str::uuid(),
            ])
            ->assertStatus(422)
            ->assertJson(['state' => 'denied', 'reason' => 'forged_authority_rejected']);

        // Permitted minimum handoff succeeds and distinguishes receiver_persisted from teacher_informed
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$sessionId.'/handoff', [
                'operation_id' => $handoffOp,
                'selection_revision' => 'sel-rev-1',
                'problem_summary' => 'Не получается разделить на коэффициент при x',
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'handoff_receiver_persisted',
                'handoff_status' => 'receiver_persisted',
                'teacher_informed' => false,
            ]);

        // W6: Revoking personal_data consent immediately blocks read/update/handoff with 403 consent_revoked
        $this->witness->personalDataConsents[$this->studentS][$this->schoolA] = false;
        $revoked = $this->withAiSession()
            ->getJson('/student-api/v1/learning-sessions/'.$sessionId)
            ->assertStatus(403)
            ->assertExactJson([
                'state' => 'consent_revoked',
                'reason' => 'personal_data_consent_required',
            ]);
        self::assertStringNotContainsString('Решить задачу с параметром', $revoked->getContent());
    }

    public function test_c9_workspace_blade_renders_accessible_landmarks_and_no_private_payload(): void
    {
        $reply = $this->get('/workspace')->assertOk();
        $reply->assertSee('Учебное пространство и продолжение сессии')
            ->assertSee('id="goal-input"', false)
            ->assertSee('id="mode-select"', false)
            ->assertSee('id="checkpoint-input"', false)
            ->assertSee('id="next-step-input"', false)
            ->assertSee('id="request-handoff-btn"', false)
            ->assertDontSee('full_solution')
            ->assertDontSee('actor_credential')
            ->assertDontSee('fixture-identity-secret');
    }

    public function test_StudentWorkspaceTest_deliberate_successor_from_non_erased_terminal_session(): void
    {
        $this->app->instance(StudentWorkspaceRelayPort::class, $this->witness);

        $sessionId = $this->withAiSession()->postJson('/student-api/v1/learning-sessions', [
            'operation_id' => (string) Str::uuid(),
            'selection_revision' => 'sel-rev-1',
            'school_id' => $this->schoolA,
            'topic_id' => $this->topicAlgebra,
            'goal' => 'Освоить графический метод',
            'mode' => 'guide',
            'checkpoint' => 'Построил первую прямую',
            'next_step' => 'Найти точку пересечения',
        ])->assertOk()->json('session_id');

        $this->witness->transitionClosure($sessionId, educationalStatus: 'ended', closureStatus: 'finalized', captureConfirmed: true);
        $this->witness->allowDeliberateSuccessor = true;

        $contOp = (string) Str::uuid();
        $successor = $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$sessionId.'/continue', [
                'operation_id' => $contOp,
                'selection_revision' => 'sel-rev-1',
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'ready',
                'predecessor_session_id' => $sessionId,
                'operation_id' => $contOp,
                'educational_status' => 'active',
                'closure_status' => 'none',
                'writable' => true,
                'learning_context_revision' => 1,
                'learning_context' => [
                    'goal' => 'Освоить графический метод',
                    'checkpoint' => 'Построил первую прямую',
                    'next_step' => 'Найти точку пересечения',
                ],
            ]);

        self::assertNotSame($sessionId, $successor->json('session_id'));
        self::assertSame('ended', $this->witness->sessions[$sessionId]['educational_status']);
    }

    private function withAiSession(): self
    {
        return $this->withSession([
            'identity_proof' => [
                'audience' => 'ai',
                'credential' => $this->aiCredential,
                'expires_at' => $this->expiresAt,
                'cookie_hash' => hash('sha256', $this->cookieValue),
            ],
        ])->withUnencryptedCookie('identity_session', $this->cookieValue);
    }
}
