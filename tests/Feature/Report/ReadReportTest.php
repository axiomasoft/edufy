<?php

declare(strict_types=1);

namespace Tests\Feature\Report;

use App\Enums\AI\SessionStatus;
use App\Models\AI\Session;
use App\Models\Identity\ParentLink;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Чтение родительских отчётов: GET /api/v1/students/{student}/reports/latest
 * и GET /api/v1/students/{student}/reports?period=week.
 *
 * Покрываем acceptance_criteria среза reports-read:
 *  - /latest: сводка последней завершённой сессии из персистнутых структурных полей в {data:{...}};
 *  - /reports?period: агрегат за окно (sessions_count, total_duration_sec, суммы задач) в {data:{...}};
 *  - метрики внимания/Edge-AI помечены 'unavailable', а не 0;
 *  - инвариант anti-exfiltration: в ответе НЕТ сырого LLM-текста/транскрипта/имени/email;
 *  - пустой /latest без завершённых сессий → 200 {data:null} (зафиксированный контракт);
 *  - авторизация: владелец-ученик и связанный опекун видят; чужой → 403 NOT_GUARDIAN; гость → 401;
 *  - неподдерживаемый period → 422.
 */
final class ReadReportTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        // pgvector нужен для миграций lib_embeddings — без расширения вся схема не накатится.
        $available = DB::connection()
            ->select("SELECT 1 FROM pg_available_extensions WHERE name = 'vector'");

        if ($available === []) {
            $this->markTestSkipped('pgvector недоступен: нужен образ pgvector/pgvector:pg16.');
        }
    }

    // --- GET /reports/latest: сводка последней завершённой сессии ------------------------

    public function test_owner_student_reads_latest_session_summary_in_data_envelope(): void
    {
        $student = User::factory()->create();

        // Старая завершённая сессия — НЕ должна попасть в /latest (берём самую свежую по ended_at).
        $this->finishedSession($student, [
            'started_at' => now()->subDays(3),
            'ended_at' => now()->subDays(3)->addMinutes(5),
            'duration_sec' => 60,
            'tasks_total' => 1,
            'tasks_completed' => 1,
            'hint_requests' => 0,
        ]);

        $latest = $this->finishedSession($student, [
            'status' => SessionStatus::Completed,
            'started_at' => now()->subMinutes(20),
            'ended_at' => now()->subMinutes(5),
            'duration_sec' => 900,
            'tasks_total' => 5,
            'tasks_completed' => 4,
            'hint_requests' => 7,
        ]);

        // AC1: сводка последней завершённой сессии из персистнутых структурных полей в {data:{...}}.
        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports/latest")
            ->assertOk()
            ->assertJsonPath('data.session_id', $latest->getKey())
            ->assertJsonPath('data.status', SessionStatus::Completed->value)
            ->assertJsonPath('data.duration_sec', 900)
            ->assertJsonPath('data.tasks_total', 5)
            ->assertJsonPath('data.tasks_completed', 4)
            ->assertJsonPath('data.hint_requests', 7)
            ->assertJsonStructure([
                'data' => [
                    'session_id', 'status', 'started_at', 'ended_at',
                    'duration_sec', 'tasks_total', 'tasks_completed', 'hint_requests', 'attention',
                ],
            ]);
    }

    public function test_latest_marks_attention_unavailable_not_zero(): void
    {
        $student = User::factory()->create();
        $this->finishedSession($student);

        // AC3: метрики внимания/Edge-AI помечены 'unavailable' (Edge AI вне MVP), а не 0.
        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports/latest")
            ->assertOk()
            ->assertJsonPath('data.attention', 'unavailable');
    }

    public function test_latest_picks_interrupted_session_as_finished(): void
    {
        $student = User::factory()->create();

        // Прерванная сессия тоже «завершённая» (scopeFinished) — попадает в /latest.
        $session = $this->finishedSession($student, [
            'status' => SessionStatus::Interrupted,
            'duration_sec' => 120,
        ]);

        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports/latest")
            ->assertOk()
            ->assertJsonPath('data.session_id', $session->getKey())
            ->assertJsonPath('data.status', SessionStatus::Interrupted->value);
    }

    public function test_latest_ignores_active_session(): void
    {
        $student = User::factory()->create();

        // Активная сессия (ещё нет итогов) — в отчёт не идёт; завершённых нет → {data:null}.
        Session::factory()->create([
            'student_id' => $student->getKey(),
            'status' => SessionStatus::Active,
            'ended_at' => null,
        ]);

        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports/latest")
            ->assertOk()
            ->assertExactJson(['data' => null]);
    }

    public function test_latest_returns_null_data_when_no_finished_sessions(): void
    {
        $student = User::factory()->create();

        // AC4: зафиксированный контракт пустого /latest — 200 {data:null}, не 404.
        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports/latest")
            ->assertOk()
            ->assertExactJson(['data' => null]);
    }

    public function test_latest_ignores_other_students_sessions(): void
    {
        $student = User::factory()->create();
        $other = User::factory()->create();

        // Завершённая сессия чужого ученика не должна протечь в /latest нашего ученика.
        $this->finishedSession($other);

        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports/latest")
            ->assertOk()
            ->assertExactJson(['data' => null]);
    }

    public function test_latest_response_has_no_raw_llm_content(): void
    {
        $student = User::factory()->create();
        $this->finishedSession($student);

        // Инвариант anti-exfiltration: ни сырого LLM-текста/транскрипта, ни имени/email,
        // ни внутренних провайдерских полей в ответе.
        $payload = $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports/latest")
            ->assertOk()
            ->json();

        $this->assertNoSensitiveContent(payload: $payload, student: $student);
    }

    // --- GET /reports?period: агрегат за окно --------------------------------------------

    public function test_owner_student_reads_period_aggregate_in_data_envelope(): void
    {
        $student = User::factory()->create();

        // Две завершённые сессии внутри окна недели.
        $this->finishedSession($student, [
            'started_at' => now()->subDays(1),
            'duration_sec' => 300,
            'tasks_total' => 4,
            'tasks_completed' => 3,
        ]);
        $this->finishedSession($student, [
            'started_at' => now()->subDays(2),
            'duration_sec' => 600,
            'tasks_total' => 6,
            'tasks_completed' => 5,
        ]);

        // AC2: агрегат за окно — sessions_count, total_duration_sec и суммы задач в {data:{...}}.
        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports?period=week")
            ->assertOk()
            ->assertJsonPath('data.period', 'week')
            ->assertJsonPath('data.sessions_count', 2)
            ->assertJsonPath('data.total_duration_sec', 900)
            ->assertJsonPath('data.tasks_total', 10)
            ->assertJsonPath('data.tasks_completed', 8)
            ->assertJsonPath('data.attention', 'unavailable')
            ->assertJsonStructure([
                'data' => [
                    'period', 'sessions_count', 'total_duration_sec',
                    'tasks_total', 'tasks_completed', 'attention',
                ],
            ]);
    }

    public function test_period_defaults_to_week_when_query_omitted(): void
    {
        $student = User::factory()->create();
        $this->finishedSession($student, ['started_at' => now()->subDays(1)]);

        // period — строка с дефолтом 'week': без query берётся неделя.
        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports")
            ->assertOk()
            ->assertJsonPath('data.period', 'week')
            ->assertJsonPath('data.sessions_count', 1);
    }

    public function test_period_excludes_sessions_outside_window(): void
    {
        $student = User::factory()->create();

        // Внутри недели — учитывается.
        $this->finishedSession($student, [
            'started_at' => now()->subDays(2),
            'duration_sec' => 300,
            'tasks_total' => 2,
            'tasks_completed' => 2,
        ]);

        // Старше недели — не входит в week-агрегат.
        $this->finishedSession($student, [
            'started_at' => now()->subDays(20),
            'duration_sec' => 999,
            'tasks_total' => 9,
            'tasks_completed' => 9,
        ]);

        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports?period=week")
            ->assertOk()
            ->assertJsonPath('data.sessions_count', 1)
            ->assertJsonPath('data.total_duration_sec', 300)
            ->assertJsonPath('data.tasks_total', 2);
    }

    public function test_period_month_includes_wider_window(): void
    {
        $student = User::factory()->create();

        $this->finishedSession($student, [
            'started_at' => now()->subDays(2),
            'duration_sec' => 100,
        ]);
        // Сессия 20 дней назад: вне недели, но внутри месяца.
        $this->finishedSession($student, [
            'started_at' => now()->subDays(20),
            'duration_sec' => 200,
        ]);

        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports?period=month")
            ->assertOk()
            ->assertJsonPath('data.period', 'month')
            ->assertJsonPath('data.sessions_count', 2)
            ->assertJsonPath('data.total_duration_sec', 300);
    }

    public function test_period_aggregate_ignores_active_and_other_students(): void
    {
        $student = User::factory()->create();
        $other = User::factory()->create();

        // Завершённая нашего ученика — считается.
        $this->finishedSession($student, [
            'started_at' => now()->subDays(1),
            'duration_sec' => 300,
        ]);
        // Активная нашего ученика — не считается (нет итогов).
        Session::factory()->create([
            'student_id' => $student->getKey(),
            'status' => SessionStatus::Active,
            'started_at' => now()->subDays(1),
            'ended_at' => null,
        ]);
        // Завершённая чужого ученика — не протекает в наш агрегат.
        $this->finishedSession($other, ['started_at' => now()->subDays(1)]);

        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports?period=week")
            ->assertOk()
            ->assertJsonPath('data.sessions_count', 1)
            ->assertJsonPath('data.total_duration_sec', 300);
    }

    public function test_period_empty_window_returns_zero_counts_but_unavailable_attention(): void
    {
        $student = User::factory()->create();

        // Нет завершённых сессий: счётчики 0, но внимание остаётся 'unavailable' (не 0).
        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports?period=week")
            ->assertOk()
            ->assertJsonPath('data.sessions_count', 0)
            ->assertJsonPath('data.total_duration_sec', 0)
            ->assertJsonPath('data.tasks_total', 0)
            ->assertJsonPath('data.attention', 'unavailable');
    }

    public function test_unsupported_period_returns_422(): void
    {
        $student = User::factory()->create();

        // AC6: неподдерживаемый period отсекается FormRequest-валидацией → 422.
        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports?period=year")
            ->assertStatus(422);
    }

    public function test_period_response_has_no_raw_llm_content(): void
    {
        $student = User::factory()->create();
        $this->finishedSession($student, ['started_at' => now()->subDays(1)]);

        // Инвариант anti-exfiltration также для агрегата за период.
        $payload = $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/reports?period=week")
            ->assertOk()
            ->json();

        $this->assertNoSensitiveContent(payload: $payload, student: $student);
    }

    // --- Авторизация: опекун / чужой / гость --------------------------------------------

    public function test_linked_guardian_reads_latest_and_period(): void
    {
        $student = User::factory()->create();
        $this->finishedSession($student, ['started_at' => now()->subDays(1)]);

        $guardian = User::factory()->create();
        ParentLink::factory()->create([
            'parent_id' => $guardian->getKey(),
            'student_id' => $student->getKey(),
        ]);

        // AC5: связанный опекун (есть строка parent_links) видит оба отчёта своего ученика.
        $this->actingAs($guardian)
            ->getJson("/api/v1/students/{$student->getKey()}/reports/latest")
            ->assertOk()
            ->assertJsonPath('data.attention', 'unavailable');

        $this->actingAs($guardian)
            ->getJson("/api/v1/students/{$student->getKey()}/reports?period=week")
            ->assertOk()
            ->assertJsonPath('data.sessions_count', 1);
    }

    public function test_foreign_parent_without_link_gets_403_not_guardian(): void
    {
        $student = User::factory()->create();
        $this->finishedSession($student);

        // AC5: посторонний без связи parent_links — IDOR заблокирован GuardianGuard.
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->getJson("/api/v1/students/{$student->getKey()}/reports/latest")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_GUARDIAN');

        $this->actingAs($stranger)
            ->getJson("/api/v1/students/{$student->getKey()}/reports?period=week")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_GUARDIAN');
    }

    public function test_guest_reading_reports_returns_401(): void
    {
        $student = User::factory()->create();
        $this->finishedSession($student);

        // AC5: без сессии — 401 (auth-мидлвар).
        $this->getJson("/api/v1/students/{$student->getKey()}/reports/latest")
            ->assertUnauthorized();

        $this->getJson("/api/v1/students/{$student->getKey()}/reports?period=week")
            ->assertUnauthorized();
    }

    /**
     * Завершённая сессия с персистнутыми итогами. Значения по умолчанию перекрываются $overrides.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function finishedSession(User $student, array $overrides = []): Session
    {
        return Session::factory()->create(array_merge([
            'student_id' => $student->getKey(),
            'status' => SessionStatus::Completed,
            'started_at' => now()->subMinutes(15),
            'ended_at' => now()->subMinutes(5),
            'duration_sec' => 600,
            'tasks_total' => 3,
            'tasks_completed' => 2,
            'hint_requests' => 1,
        ], $overrides));
    }

    /**
     * Доказывает инвариант anti-exfiltration: в ответе нет сырого LLM-контента, транскрипта,
     * имени/email ученика и внутренних провайдерских полей сессии.
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertNoSensitiveContent(array $payload, User $student): void
    {
        $flat = json_encode($payload, JSON_THROW_ON_ERROR);

        // ПД ученика не должны утечь в отчёт.
        $this->assertStringNotContainsString($student->email, $flat);
        if ($student->name !== null && $student->name !== '') {
            $this->assertStringNotContainsString($student->name, $flat);
        }

        // Сырые/внутренние поля сессии не выставляются наружу.
        $forbiddenKeys = [
            'transcript', 'task_text', 'raw', 'content', 'message', 'prompt',
            'llm_model', 'vlm_model', 'stt_provider', 'student_id', 'email', 'name',
        ];

        $data = $payload['data'] ?? [];
        $keys = is_array($data) ? array_keys($data) : [];

        foreach ($forbiddenKeys as $forbidden) {
            $this->assertNotContains(
                $forbidden,
                $keys,
                "Отчёт не должен отдавать поле '{$forbidden}' (anti-exfiltration).",
            );
        }
    }
}
