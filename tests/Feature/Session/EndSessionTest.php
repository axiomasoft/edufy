<?php

declare(strict_types=1);

namespace Tests\Feature\Session;

use App\Enums\AI\SessionStatus;
use App\Enums\Lesson\LessonStatus;
use App\Jobs\Session\GenerateSessionReportJob;
use App\Models\AI\Session;
use App\Models\Lesson\Lesson;
use App\Models\User\User;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Завершение ИИ-сессии владельцем: POST /api/v1/sessions/{session}/end.
 *
 * Покрываем все критерии приёмки: happy-path (FSM active→completed на сессии и уроке,
 * ended_at/duration_sec на обеих сущностях, конверт {data}), диспатч отчёта по порогу
 * длительности (US-012: >=180с — да, <180с — нет), идемпотентность повторного end (409,
 * без второго перехода и второго Job), а также owner-guard (403/404/401).
 */
final class EndSessionTest extends TestCase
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

    public function test_owner_ends_session_and_lesson_with_completed_status_and_duration(): void
    {
        $student = $this->studentWithRole();
        // Сессия идёт 5 минут — комфортно выше порога; используем для проверки длительности.
        [$session, $lesson] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        $response = $this->actingAs($student)->postJson("/api/v1/sessions/{$session->getKey()}/end");

        $response->assertOk();

        // FSM-переход active → completed произошёл на ОБЕИХ сущностях.
        $session->refresh();
        $lesson->refresh();
        $this->assertSame(SessionStatus::Completed, $session->status);
        $this->assertSame(LessonStatus::Completed, $lesson->status);

        // На обеих заполнены ended_at и duration_sec (= ended_at − started_at ≈ 300с).
        $this->assertNotNull($session->ended_at);
        $this->assertNotNull($lesson->ended_at);
        $this->assertSame(300, $session->duration_sec);
        $this->assertSame(300, $lesson->duration_sec);
    }

    public function test_response_is_wrapped_in_data_envelope(): void
    {
        $student = $this->studentWithRole();
        [$session, $lesson] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        $response = $this->actingAs($student)->postJson("/api/v1/sessions/{$session->getKey()}/end");

        // Единый API-конверт {data: ...}: поля сессии и вложенного урока под ключом data.
        $response->assertOk()
            ->assertJsonPath('data.id', $session->getKey())
            ->assertJsonPath('data.status', SessionStatus::Completed->value)
            ->assertJsonPath('data.duration_sec', 300)
            ->assertJsonPath('data.lesson.id', $lesson->getKey())
            ->assertJsonPath('data.lesson.status', LessonStatus::Completed->value)
            ->assertJsonPath('data.lesson.duration_sec', 300);
    }

    public function test_report_job_is_dispatched_for_session_at_least_three_minutes(): void
    {
        Bus::fake();

        $student = $this->studentWithRole();
        // Ровно 3 минуты — граница порога US-012 (>=180): отчёт ставится в очередь.
        [$session] = $this->activeSession($student, startedAt: now()->subSeconds(180));

        $this->actingAs($student)->postJson("/api/v1/sessions/{$session->getKey()}/end")->assertOk();

        Bus::assertDispatched(
            GenerateSessionReportJob::class,
            fn (GenerateSessionReportJob $job): bool => $job->sessionId === $session->getKey(),
        );
    }

    public function test_report_job_is_not_dispatched_for_short_session(): void
    {
        Bus::fake();

        $student = $this->studentWithRole();
        // 179 секунд — на секунду ниже порога: короткая сессия отчёт не получает (US-012).
        [$session] = $this->activeSession($student, startedAt: now()->subSeconds(179));

        $this->actingAs($student)->postJson("/api/v1/sessions/{$session->getKey()}/end")->assertOk();

        Bus::assertNotDispatched(GenerateSessionReportJob::class);
    }

    public function test_repeated_end_is_idempotent_returns_409_without_second_transition_or_job(): void
    {
        Bus::fake();

        $student = $this->studentWithRole();
        [$session, $lesson] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        // Первый end завершает сессию штатно и ставит один отчётный Job.
        $this->actingAs($student)->postJson("/api/v1/sessions/{$session->getKey()}/end")->assertOk();

        $session->refresh();
        $lesson->refresh();
        $firstEndedAt = $session->ended_at;
        $lessonFirstEndedAt = $lesson->ended_at;

        // Повторный end уже завершённой сессии: 409, второго перехода нет.
        $response = $this->actingAs($student)->postJson("/api/v1/sessions/{$session->getKey()}/end");

        $response->assertStatus(409)
            ->assertJsonPath('error.code', 'SESSION_ALREADY_COMPLETED');

        // Статусы и ended_at не переписаны вторым переходом.
        $session->refresh();
        $lesson->refresh();
        $this->assertSame(SessionStatus::Completed, $session->status);
        $this->assertSame(LessonStatus::Completed, $lesson->status);
        $this->assertEquals($firstEndedAt, $session->ended_at);
        $this->assertEquals($lessonFirstEndedAt, $lesson->ended_at);

        // Отчётный Job диспатчился ровно один раз — повторный end второго не ставит.
        Bus::assertDispatchedTimes(GenerateSessionReportJob::class, 1);
    }

    public function test_foreign_session_returns_403(): void
    {
        $owner = $this->studentWithRole();
        $intruder = $this->studentWithRole();
        [$session] = $this->activeSession($owner, startedAt: now()->subMinutes(5));

        $response = $this->actingAs($intruder)->postJson("/api/v1/sessions/{$session->getKey()}/end");

        $response->assertForbidden();

        // Чужой end ничего не меняет: сессия остаётся активной.
        $session->refresh();
        $this->assertSame(SessionStatus::Active, $session->status);
    }

    public function test_nonexistent_session_returns_404(): void
    {
        $student = $this->studentWithRole();

        $response = $this->actingAs($student)
            ->postJson('/api/v1/sessions/00000000-0000-0000-0000-000000000000/end');

        $response->assertNotFound();
    }

    public function test_unauthenticated_request_returns_401(): void
    {
        $student = $this->studentWithRole();
        [$session] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        $response = $this->postJson("/api/v1/sessions/{$session->getKey()}/end");

        $response->assertUnauthorized();
    }

    private function studentWithRole(): User
    {
        $student = User::factory()->create();

        return $student;
    }

    /**
     * Активная ИИ-сессия с подчинённым активным уроком (замкнутая двусторонняя связь).
     * started_at управляет длительностью, которую Action посчитает относительно now().
     *
     * @return array{0: Session, 1: Lesson}
     */
    private function activeSession(User $student, CarbonInterface $startedAt): array
    {
        $lesson = Lesson::factory()->create([
            'student_id' => $student->getKey(),
            'status' => LessonStatus::Active,
            'started_at' => $startedAt,
        ]);

        $session = Session::factory()->create([
            'lesson_id' => $lesson->getKey(),
            'student_id' => $student->getKey(),
            'discipline_id' => $lesson->discipline_id,
            'status' => SessionStatus::Active,
            'started_at' => $startedAt,
        ]);

        $lesson->update(['ai_session_id' => $session->getKey()]);

        return [$session, $lesson];
    }
}
