<?php

declare(strict_types=1);

namespace Tests\Feature\Session;

use App\Enums\AI\SessionStatus;
use App\Enums\Lesson\LessonStatus;
use App\Models\AI\Session;
use App\Models\Identity\StudentProfile;
use App\Models\Lesson\Lesson;
use App\Models\User\User;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Детерминированные счётчики StudentProfile растут при завершении сессии
 * (POST /api/v1/sessions/{session}/end → EndSessionAction → StudentStoreRepository::bumpProgress).
 *
 * Критерии приёмки:
 *  - total_sessions +1, total_study_minutes += round(duration/60), last_session_at = ended_at;
 *  - streak_days по календарной дате предыдущей сессии (тот же день — без накрутки, вчера — +1,
 *    разрыв 2+ дня — сброс в 1, первая сессия — 1);
 *  - идемпотентный повторный end (409) счётчики второй раз НЕ двигает;
 *  - сессия без 1:1-профиля завершается штатно (инкремент пропускается, без падения).
 */
final class ProfileProgressOnEndSessionTest extends TestCase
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

    public function test_end_session_increments_deterministic_profile_counters(): void
    {
        $student = User::factory()->create();
        // Профиль с нулевыми счётчиками и без предыдущей сессии (первая в жизни).
        $profile = StudentProfile::factory()->create([
            'student_id' => $student->getKey(),
            'total_sessions' => 0,
            'total_study_minutes' => 0,
            'streak_days' => 0,
            'last_session_at' => null,
        ]);

        // Сессия идёт 5 минут (300с) — round(300/60) = 5 минут учёбы.
        [$session] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        $this->actingAs($student)->postJson("/api/v1/sessions/{$session->getKey()}/end")->assertOk();

        $session->refresh();
        $profile->refresh();

        $this->assertSame(1, $profile->total_sessions);
        $this->assertSame(5, $profile->total_study_minutes);
        // last_session_at равен ended_at завершённой сессии.
        $this->assertNotNull($profile->last_session_at);
        $this->assertEquals(
            $session->ended_at->toDateTimeString(),
            $profile->last_session_at->toDateTimeString(),
        );
        // Первая сессия открывает серию в 1.
        $this->assertSame(1, $profile->streak_days);
    }

    public function test_study_minutes_use_rounded_duration(): void
    {
        $student = User::factory()->create();
        $profile = StudentProfile::factory()->create([
            'student_id' => $student->getKey(),
            'total_study_minutes' => 0,
        ]);

        // 150 секунд → round(150/60) = round(2.5) = 3 минуты (а не floor=2).
        [$session] = $this->activeSession($student, startedAt: now()->subSeconds(150));

        $this->actingAs($student)->postJson("/api/v1/sessions/{$session->getKey()}/end")->assertOk();

        $profile->refresh();
        $this->assertSame(3, $profile->total_study_minutes);
    }

    public function test_streak_continues_when_previous_session_was_yesterday(): void
    {
        $student = User::factory()->create();
        // Предыдущая сессия — вчера, серия 4: сегодняшняя продолжает её до 5.
        $profile = StudentProfile::factory()->create([
            'student_id' => $student->getKey(),
            'streak_days' => 4,
            'last_session_at' => now()->subDay(),
        ]);

        [$session] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        $this->actingAs($student)->postJson("/api/v1/sessions/{$session->getKey()}/end")->assertOk();

        $profile->refresh();
        $this->assertSame(5, $profile->streak_days);
    }

    public function test_streak_unchanged_when_previous_session_was_same_day(): void
    {
        $student = User::factory()->create();
        // Предыдущая сессия сегодня, серия 3: ещё одна сессия за тот же день серию не накручивает.
        $profile = StudentProfile::factory()->create([
            'student_id' => $student->getKey(),
            'streak_days' => 3,
            'last_session_at' => now()->startOfDay()->addHours(2),
        ]);

        [$session] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        $this->actingAs($student)->postJson("/api/v1/sessions/{$session->getKey()}/end")->assertOk();

        $profile->refresh();
        $this->assertSame(3, $profile->streak_days);
    }

    public function test_streak_resets_when_gap_two_or_more_days(): void
    {
        $student = User::factory()->create();
        // Предыдущая сессия 3 дня назад, серия 7: разрыв сбрасывает серию в 1.
        $profile = StudentProfile::factory()->create([
            'student_id' => $student->getKey(),
            'streak_days' => 7,
            'last_session_at' => now()->subDays(3),
        ]);

        [$session] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        $this->actingAs($student)->postJson("/api/v1/sessions/{$session->getKey()}/end")->assertOk();

        $profile->refresh();
        $this->assertSame(1, $profile->streak_days);
    }

    public function test_repeated_idempotent_end_does_not_increment_counters_twice(): void
    {
        $student = User::factory()->create();
        $profile = StudentProfile::factory()->create([
            'student_id' => $student->getKey(),
            'total_sessions' => 0,
            'total_study_minutes' => 0,
        ]);

        [$session] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        // Первый end двигает счётчики один раз.
        $this->actingAs($student)->postJson("/api/v1/sessions/{$session->getKey()}/end")->assertOk();

        $profile->refresh();
        $this->assertSame(1, $profile->total_sessions);
        $this->assertSame(5, $profile->total_study_minutes);
        $afterFirstLastSession = $profile->last_session_at;

        // Повторный end уже завершённой сессии — 409, счётчики НЕ трогаются второй раз.
        $this->actingAs($student)
            ->postJson("/api/v1/sessions/{$session->getKey()}/end")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'SESSION_ALREADY_COMPLETED');

        $profile->refresh();
        $this->assertSame(1, $profile->total_sessions);
        $this->assertSame(5, $profile->total_study_minutes);
        $this->assertEquals(
            $afterFirstLastSession->toDateTimeString(),
            $profile->last_session_at->toDateTimeString(),
        );
    }

    public function test_end_session_without_profile_succeeds_and_skips_increment(): void
    {
        // У ученика нет 1:1-профиля — end должен пройти штатно, без падения.
        $student = User::factory()->create();
        $this->assertNull(StudentProfile::query()->find($student->getKey()));

        [$session] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        $this->actingAs($student)->postJson("/api/v1/sessions/{$session->getKey()}/end")->assertOk();

        $session->refresh();
        $this->assertSame(SessionStatus::Completed, $session->status);
        $this->assertNull(StudentProfile::query()->find($student->getKey()));
    }

    /**
     * Активная ИИ-сессия с подчинённым активным уроком (замкнутая двусторонняя связь).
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
