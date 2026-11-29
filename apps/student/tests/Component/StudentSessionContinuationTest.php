<?php

declare(strict_types=1);

namespace Tests\Component;

use App\StudentServiceProvider;
use App\Workspace\HttpStudentWorkspaceRelay;
use App\Workspace\StudentWorkspaceRelayPort;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\SyntheticStudentWorkspaceRelay;

require_once dirname(__DIR__).'/Fixtures/SyntheticStudentWorkspaceRelay.php';

/**
 * I26 Student BFF session continuation, compare-and-set conflict, closure, erasure, and isolation verification
 * (W5, W6, C1, C2, C3, C5, C6, C7, C10).
 */
final class StudentSessionContinuationTest extends ServiceTestCase
{
    private SyntheticStudentWorkspaceRelay $witness;

    private string $studentS;

    private string $learnerT;

    private string $schoolA;

    private string $schoolB;

    private string $topicOne;

    private string $topicTwo;

    private string $aiCredentialS;

    private string $aiCredentialT;

    private string $cookieS;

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

        $this->studentS = (string) Str::uuid();
        $this->learnerT = (string) Str::uuid();
        $this->schoolA = (string) Str::uuid();
        $this->schoolB = (string) Str::uuid();
        $this->topicOne = 'topic-geometry-triangles';
        $this->topicTwo = 'topic-geometry-circles';
        $this->aiCredentialS = str_repeat('S', 43);
        $this->aiCredentialT = str_repeat('T', 43);
        $this->cookieS = 'opaque-identity-cookie-s';
        $this->expiresAt = now()->addMinutes(15)->utc()->format('Y-m-d\TH:i:s\Z');

        $this->witness = new SyntheticStudentWorkspaceRelay;
        $this->witness->authorizeActor($this->aiCredentialS, $this->studentS, $this->schoolA, consent: true);
        $this->witness->authorizeActor($this->aiCredentialT, $this->learnerT, $this->schoolB, consent: true);
        $this->witness->schoolChoices[$this->schoolA] = [
            [
                'school_id' => $this->schoolA,
                'school_label' => 'Лицей №2',
                'topic_id' => $this->topicOne,
                'topic_label' => 'Признаки равенства треугольников',
                'discipline_label' => 'Геометрия',
                'module_id' => null,
            ],
            [
                'school_id' => $this->schoolA,
                'school_label' => 'Лицей №2',
                'topic_id' => $this->topicTwo,
                'topic_label' => 'Окружность и касательная',
                'discipline_label' => 'Геометрия',
                'module_id' => null,
            ],
        ];
        $this->witness->schoolChoices[$this->schoolB] = [
            [
                'school_id' => $this->schoolB,
                'school_label' => 'Школа B',
                'topic_id' => $this->topicOne,
                'topic_label' => 'Признаки равенства треугольников',
                'discipline_label' => 'Геометрия',
                'module_id' => null,
            ],
        ];
    }

    public function test_w5_c1_active_continuation_compare_and_set_stale_checkpoint_conflict_and_noop(): void
    {
        $this->app->instance(StudentWorkspaceRelayPort::class, $this->witness);

        $started = $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions', [
                'operation_id' => (string) Str::uuid(),
                'selection_revision' => 'sel-rev-1',
                'school_id' => $this->schoolA,
                'topic_id' => $this->topicOne,
                'goal' => 'Доказать первый признак равенства треугольников',
                'mode' => 'explain',
                'checkpoint' => 'Начертил два треугольника',
                'next_step' => 'Сравнить две стороны и угол между ними',
            ])->assertOk();
        $sessionId = $started->json('session_id');

        // C1: Refresh/discover and read while provider is unavailable returns same session without new Run/Turn/cost
        $this->witness->aiAvailability = 'provider_unavailable';
        $this->withAiSession()
            ->getJson('/student-api/v1/learning-sessions?school_id='.$this->schoolA)
            ->assertOk()
            ->assertJson([
                'state' => 'ready',
                'history_complete' => false,
                'sessions' => [
                    [
                        'session_id' => $sessionId,
                        'topic_id' => $this->topicOne,
                        'learning_context_revision' => 1,
                        'has_learning_context' => true,
                    ],
                ],
            ]);

        $this->withAiSession()
            ->getJson('/student-api/v1/learning-sessions/'.$sessionId)
            ->assertOk()
            ->assertJson([
                'state' => 'ready',
                'session_id' => $sessionId,
                'learning_context_revision' => 1,
                'ai_availability' => 'provider_unavailable',
                'conversation_ref' => null,
                'runtime_ref' => null,
            ]);

        // W5: Equal data at current revision 1 is a no-op and does not advance revision
        $this->withAiSession()
            ->patchJson('/student-api/v1/learning-sessions/'.$sessionId.'/context', [
                'operation_id' => (string) Str::uuid(),
                'selection_revision' => 'sel-rev-1',
                'expected_revision' => 1,
                'goal' => 'Доказать первый признак равенства треугольников',
                'mode' => 'explain',
                'checkpoint' => 'Начертил два треугольника',
                'next_step' => 'Сравнить две стороны и угол между ними',
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'saved',
                'noop' => true,
                'learning_context_revision' => 1,
            ]);

        // W5: Tab 1 saves updated checkpoint C2 -> advances revision to 2
        $this->withAiSession()
            ->patchJson('/student-api/v1/learning-sessions/'.$sessionId.'/context', [
                'operation_id' => (string) Str::uuid(),
                'selection_revision' => 'sel-rev-1',
                'expected_revision' => 1,
                'goal' => 'Доказать первый признак равенства треугольников',
                'mode' => 'check',
                'checkpoint' => 'Доказал совпадение вершин при наложении',
                'next_step' => 'Решить задачу по готовому чертежу',
            ])
            ->assertOk()
            ->assertJson([
                'state' => 'saved',
                'noop' => false,
                'learning_context_revision' => 2,
            ]);

        // W5: Tab 2 submits stale expected_revision=1 (even with identical text) -> 409 stale_checkpoint with current r2
        $this->withAiSession()
            ->patchJson('/student-api/v1/learning-sessions/'.$sessionId.'/context', [
                'operation_id' => (string) Str::uuid(),
                'selection_revision' => 'sel-rev-1',
                'expected_revision' => 1,
                'goal' => 'Доказать первый признак равенства треугольников',
                'mode' => 'check',
                'checkpoint' => 'Доказал совпадение вершин при наложении',
                'next_step' => 'Решить задачу по готовому чертежу',
            ])
            ->assertStatus(409)
            ->assertJson([
                'state' => 'stale_checkpoint',
                'reason' => 'revision_conflict',
                'learning_context_revision' => 2,
                'learning_context' => [
                    'checkpoint' => 'Доказал совпадение вершин при наложении',
                ],
            ]);
    }

    public function test_c2_independent_topics_and_cross_school_learner_null_school_isolation(): void
    {
        $this->app->instance(StudentWorkspaceRelayPort::class, $this->witness);

        // Two independent topics with identical goal text stay completely separate sessions
        $ea1 = $this->withAiSession()->postJson('/student-api/v1/learning-sessions', [
            'operation_id' => (string) Str::uuid(),
            'selection_revision' => 'sel-rev-1',
            'school_id' => $this->schoolA,
            'topic_id' => $this->topicOne,
            'goal' => 'Подготовиться к контрольной',
            'mode' => 'practice',
        ])->assertOk()->json('session_id');

        $ea2 = $this->withAiSession()->postJson('/student-api/v1/learning-sessions', [
            'operation_id' => (string) Str::uuid(),
            'selection_revision' => 'sel-rev-1',
            'school_id' => $this->schoolA,
            'topic_id' => $this->topicTwo,
            'goal' => 'Подготовиться к контрольной',
            'mode' => 'practice',
        ])->assertOk()->json('session_id');

        self::assertNotSame($ea1, $ea2);

        // Foreign learner T session on school B and null-school legacy row are inaccessible to student S
        $foreignSessionId = (string) Str::uuid();
        $nullSchoolSessionId = (string) Str::uuid();
        $this->witness->sessions[$foreignSessionId] = [
            'session_id' => $foreignSessionId,
            'operation_id' => (string) Str::uuid(),
            'learner_id' => $this->learnerT,
            'school_id' => $this->schoolB,
            'topic_id' => $this->topicOne,
            'module_id' => null,
            'selection_revision' => 'sel-rev-1',
            'educational_status' => 'active',
            'initialization_status' => 'ready',
            'closure_status' => 'none',
            'learning_context' => ['version' => 1, 'goal' => 'Секретная цель T', 'mode' => 'explain', 'checkpoint' => null, 'next_step' => null],
            'learning_context_revision' => 1,
            'erased' => false,
        ];
        $this->witness->sessions[$nullSchoolSessionId] = [
            'session_id' => $nullSchoolSessionId,
            'operation_id' => (string) Str::uuid(),
            'learner_id' => $this->studentS,
            'school_id' => null,
            'topic_id' => $this->topicOne,
            'module_id' => null,
            'selection_revision' => 'sel-rev-1',
            'educational_status' => 'active',
            'initialization_status' => 'ready',
            'closure_status' => 'none',
            'learning_context' => ['version' => 1, 'goal' => 'Private tutoring row', 'mode' => 'explain', 'checkpoint' => null, 'next_step' => null],
            'learning_context_revision' => 1,
            'erased' => false,
        ];

        foreach ([$foreignSessionId, $nullSchoolSessionId] as $deniedId) {
            $res = $this->withAiSession()->getJson('/student-api/v1/learning-sessions/'.$deniedId)->assertStatus(403);
            self::assertStringNotContainsString('Секретная цель T', $res->getContent());
            self::assertStringNotContainsString('Private tutoring row', $res->getContent());
        }
    }

    public function test_c3_c5_c6_close_wins_terminal_readonly_closure_output_gating_and_erasure_anti_resurrection(): void
    {
        $this->app->instance(StudentWorkspaceRelayPort::class, $this->witness);

        $sessionId = $this->withAiSession()->postJson('/student-api/v1/learning-sessions', [
            'operation_id' => (string) Str::uuid(),
            'selection_revision' => 'sel-rev-1',
            'school_id' => $this->schoolA,
            'topic_id' => $this->topicOne,
            'goal' => 'Изучить свойства касательной',
            'mode' => 'explain',
            'checkpoint' => 'Радиус перпендикулярен касательной',
        ])->assertOk()->json('session_id');

        // C6: Erasure clears learning text and advances revision to 2; pre-erasure tab replaying r1 conflicts
        $this->witness->eraseSessionContext($sessionId);

        $this->withAiSession()
            ->patchJson('/student-api/v1/learning-sessions/'.$sessionId.'/context', [
                'operation_id' => (string) Str::uuid(),
                'selection_revision' => 'sel-rev-1',
                'expected_revision' => 1,
                'goal' => 'Изучить свойства касательной',
                'mode' => 'explain',
                'checkpoint' => 'Старый черновик до удаления',
            ])
            ->assertStatus(409)
            ->assertJson([
                'state' => 'stale_checkpoint',
                'reason' => 'revision_conflict',
                'learning_context_revision' => 2,
                'learning_context' => null,
                'erased' => true,
            ]);

        // C3 & C5: Close session with pending closure -> read returns session_closed, writable=false, finalized_output=null
        $this->witness->transitionClosure(
            $sessionId,
            educationalStatus: 'ended',
            closureStatus: 'pending',
            captureConfirmed: false,
            disclosureAuthorized: true,
            finalizedOutput: ['summary' => 'Неопубликованный итог', 'published_at' => '2026-11-07T12:00:00Z'],
        );

        $closedRead = $this->withAiSession()
            ->getJson('/student-api/v1/learning-sessions/'.$sessionId)
            ->assertOk()
            ->assertJson([
                'state' => 'session_closed',
                'educational_status' => 'ended',
                'closure_status' => 'pending',
                'writable' => false,
                'finalized_output' => null,
            ]);
        self::assertStringNotContainsString('Неопубликованный итог', $closedRead->getContent());

        // C3: Edit attempt against closed session is refused with 409 session_closed
        $this->withAiSession()
            ->patchJson('/student-api/v1/learning-sessions/'.$sessionId.'/context', [
                'operation_id' => (string) Str::uuid(),
                'selection_revision' => 'sel-rev-1',
                'expected_revision' => 2,
                'goal' => 'Попытка переоткрыть закрытую сессию',
                'mode' => 'explain',
            ])
            ->assertStatus(409)
            ->assertJson(['state' => 'session_closed', 'writable' => false]);

        // C5: Once finalized AND capture_confirmed AND disclosure_authorized, finalized_output is visible
        $this->witness->transitionClosure(
            $sessionId,
            educationalStatus: 'ended',
            closureStatus: 'finalized',
            captureConfirmed: true,
            disclosureAuthorized: true,
            finalizedOutput: ['summary' => 'Итог подтверждён владельцем', 'published_at' => '2026-11-07T12:10:00Z'],
        );
        $this->withAiSession()
            ->getJson('/student-api/v1/learning-sessions/'.$sessionId)
            ->assertOk()
            ->assertJsonPath('finalized_output.summary', 'Итог подтверждён владельцем');

        // C3/SC5: Deliberate successor refuses when SC5 policy is off, and refuses copying erased context even when on
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$sessionId.'/continue', [
                'operation_id' => (string) Str::uuid(),
                'selection_revision' => 'sel-rev-1',
            ])
            ->assertStatus(409)
            ->assertJson(['state' => 'session_closed', 'reason' => 'terminal_continuation_policy_unavailable']);

        $this->witness->allowDeliberateSuccessor = true;
        $this->withAiSession()
            ->postJson('/student-api/v1/learning-sessions/'.$sessionId.'/continue', [
                'operation_id' => (string) Str::uuid(),
                'selection_revision' => 'sel-rev-1',
            ])
            ->assertStatus(409)
            ->assertJson(['state' => 'conflict', 'reason' => 'erased_context_cannot_be_copied']);
    }

    public function test_c7_c10_http_relay_transport_faults_and_exact_expiry_are_fail_closed(): void
    {
        $this->app->singleton(StudentWorkspaceRelayPort::class, HttpStudentWorkspaceRelay::class);

        // C7: Pending, unknown, redirect, 503, and malformed upstream replies return safe 503 unavailable
        foreach ([
            [202, ['status' => 'pending']],
            [200, ['status' => 'done', 'outcome' => 'unknown']],
            [302, []],
            [503, ['private_text' => 'secret-sql-error']],
        ] as [$status, $body]) {
            Http::fake(['*' => Http::response($body, $status, ['Location' => 'https://foreign.test'])]);
            $reply = $this->withAiSession()->getJson('/student-api/v1/context');
            $reply->assertStatus(503)->assertExactJson(['state' => 'unavailable']);
            self::assertStringNotContainsString('secret-sql-error', $reply->getContent());
        }

        // W6: Exact proof expiry (expires_at <= now) refuses with 401 expired and makes zero network requests
        Http::fake();
        $expiredNow = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $this->withSession([
            'identity_proof' => [
                'audience' => 'ai',
                'credential' => $this->aiCredentialS,
                'expires_at' => $expiredNow,
                'cookie_hash' => hash('sha256', $this->cookieS),
            ],
        ])->withUnencryptedCookie('identity_session', $this->cookieS)
            ->getJson('/student-api/v1/context')
            ->assertStatus(401)
            ->assertExactJson(['state' => 'expired']);
        Http::assertNothingSent();
    }

    public function test_StudentContinuationTest_disabled_workspace_surface_refuses_without_owner_calls(): void
    {
        $this->app->instance(StudentWorkspaceRelayPort::class, $this->witness);
        config(['student.workspace_enabled' => false]);

        $this->withAiSession()
            ->getJson('/student-api/v1/context')
            ->assertStatus(503)
            ->assertExactJson(['state' => 'unavailable']);
        self::assertCount(0, $this->witness->calls);
    }

    public static function secureCookiePolicies(): array
    {
        return [
            'secure' => ['true', true],
            'insecure' => ['false', false],
            'request-aware' => ['null', null],
            'secure default' => [null, true],
        ];
    }

    #[DataProvider('secureCookiePolicies')]
    public function test_production_provider_keeps_redis_and_applies_the_cookie_policy(?string $setting, ?bool $expected): void
    {
        $server = $_SERVER;
        $env = $_ENV;
        $previous = getenv('SESSION_SECURE_COOKIE');
        $environment = $this->app->environment();
        $session = config('session');
        try {
            $_SERVER['APP_ENV'] = 'production';
            $_SERVER['SESSION_DRIVER'] = 'redis';
            if ($setting === null) {
                unset($_SERVER['SESSION_SECURE_COOKIE'], $_ENV['SESSION_SECURE_COOKIE']);
                putenv('SESSION_SECURE_COOKIE');
            } else {
                $_SERVER['SESSION_SECURE_COOKIE'] = $setting;
            }
            $this->app->detectEnvironment(static fn (): string => Env::get('APP_ENV'));
            // Laravel sets the driver from SESSION_DRIVER before providers boot.
            config(['session.driver' => Env::get('SESSION_DRIVER')]);
            (new StudentServiceProvider($this->app))->boot();

            self::assertTrue($this->app->environment('production'));
            self::assertSame('redis', config('session.driver'));
            self::assertSame($expected, config('session.secure'));
        } finally {
            $_SERVER = $server;
            $_ENV = $env;
            putenv($previous === false ? 'SESSION_SECURE_COOKIE' : 'SESSION_SECURE_COOKIE='.$previous);
            $this->app->detectEnvironment(static fn (): string => $environment);
            config(['session' => $session]);
        }
    }

    private function withAiSession(): self
    {
        return $this->withSession([
            'identity_proof' => [
                'audience' => 'ai',
                'credential' => $this->aiCredentialS,
                'expires_at' => $this->expiresAt,
                'cookie_hash' => hash('sha256', $this->cookieS),
            ],
        ])->withUnencryptedCookie('identity_session', $this->cookieS);
    }
}
