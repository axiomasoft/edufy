<?php

declare(strict_types=1);

namespace Tests\Feature\Session;

use App\Enums\AI\SessionStatus;
use App\Models\AI\Session;
use App\Models\Identity\ParentLink;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Чтение состояния/итогов сессии + история: GET /api/v1/sessions/{session}
 * и GET /api/v1/students/{student}/sessions.
 *
 * Покрываем acceptance_criteria среза session-read: детали сессии владельцу-ученику и
 * связанному опекуну в конверте {data:{...}} (status/started_at/ended_at/duration_sec +
 * агрегаты задач), историю с пагинацией ?page&per_page в формате {data:[...], meta:{...}}
 * (meta содержит current_page/per_page/total), а также IDOR-негативы (чужая сессия /
 * чужой student_id → 403) и гостя → 401.
 */
final class ReadSessionTest extends TestCase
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

    // --- GET /api/v1/sessions/{session}: детали/итоги ----------------------------------

    public function test_owner_student_reads_session_details_in_data_envelope(): void
    {
        $student = User::factory()->create();
        $session = $this->completedSession($student);

        // AC1: владелец-ученик видит детали в конверте {data:{...}} с персистнутыми итогами.
        $this->actingAs($student)
            ->getJson("/api/v1/sessions/{$session->getKey()}")
            ->assertOk()
            ->assertJsonPath('data.id', $session->getKey())
            ->assertJsonPath('data.status', SessionStatus::Completed->value)
            ->assertJsonPath('data.duration_sec', 300)
            ->assertJsonPath('data.tasks_total', 4)
            ->assertJsonPath('data.tasks_completed', 3)
            ->assertJsonStructure([
                'data' => ['id', 'status', 'started_at', 'ended_at', 'duration_sec', 'tasks_total', 'tasks_completed'],
            ]);
    }

    public function test_linked_guardian_reads_session_details(): void
    {
        $student = User::factory()->create();
        $session = $this->completedSession($student);

        $guardian = User::factory()->create();
        ParentLink::factory()->create([
            'parent_id' => $guardian->getKey(),
            'student_id' => $student->getKey(),
        ]);

        // AC1: связанный родитель (есть строка parent_links) тоже читает детали сессии.
        $this->actingAs($guardian)
            ->getJson("/api/v1/sessions/{$session->getKey()}")
            ->assertOk()
            ->assertJsonPath('data.id', $session->getKey())
            ->assertJsonPath('data.tasks_completed', 3);
    }

    public function test_foreign_session_returns_403_not_guardian(): void
    {
        $student = User::factory()->create();
        $session = $this->completedSession($student);

        // Посторонний без связи parent_links — IDOR заблокирован GuardianGuard.
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->getJson("/api/v1/sessions/{$session->getKey()}")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_GUARDIAN');
    }

    public function test_nonexistent_session_returns_404(): void
    {
        $student = User::factory()->create();

        $this->actingAs($student)
            ->getJson('/api/v1/sessions/00000000-0000-0000-0000-000000000000')
            ->assertNotFound();
    }

    public function test_guest_reading_session_returns_401(): void
    {
        $student = User::factory()->create();
        $session = $this->completedSession($student);

        // AC4: без сессии — 401.
        $this->getJson("/api/v1/sessions/{$session->getKey()}")
            ->assertUnauthorized();
    }

    // --- GET /api/v1/students/{student}/sessions: история с пагинацией -------------------

    public function test_owner_student_reads_own_history_with_pagination_meta(): void
    {
        $student = User::factory()->create();
        $this->historySessions($student, count: 3);

        // AC2: история в конверте {data:[...], meta:{...}}; meta несёт current_page/per_page/total.
        $response = $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/sessions?per_page=2&page=1");

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonStructure([
                'data' => [['id', 'status', 'started_at', 'ended_at', 'duration_sec', 'tasks_total', 'tasks_completed']],
                'meta' => ['current_page', 'per_page', 'total'],
            ]);
    }

    public function test_history_second_page_returns_remaining_item(): void
    {
        $student = User::factory()->create();
        $this->historySessions($student, count: 3);

        // ?page=2 при per_page=2 отдаёт остаток (3-я запись), meta.current_page=2.
        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/sessions?per_page=2&page=2")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.total', 3);
    }

    public function test_linked_guardian_reads_student_history(): void
    {
        $student = User::factory()->create();
        $this->historySessions($student, count: 2);

        $guardian = User::factory()->create();
        ParentLink::factory()->create([
            'parent_id' => $guardian->getKey(),
            'student_id' => $student->getKey(),
        ]);

        // AC2: связанный опекун читает историю своего ученика.
        $this->actingAs($guardian)
            ->getJson("/api/v1/students/{$student->getKey()}/sessions")
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_history_returns_only_target_student_sessions(): void
    {
        $student = User::factory()->create();
        $this->historySessions($student, count: 2);

        // Сессии другого ученика не должны протекать в выборку владельца.
        $other = User::factory()->create();
        $this->historySessions($other, count: 5);

        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/sessions")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2);
    }

    public function test_foreign_student_history_returns_403_not_guardian(): void
    {
        $student = User::factory()->create();
        $this->historySessions($student, count: 2);

        // AC3: посторонний без связи на этого ученика — 403 (GuardianGuard).
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->getJson("/api/v1/students/{$student->getKey()}/sessions")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_GUARDIAN');
    }

    public function test_guest_reading_history_returns_401(): void
    {
        $student = User::factory()->create();
        $this->historySessions($student, count: 1);

        // AC4: без сессии — 401.
        $this->getJson("/api/v1/students/{$student->getKey()}/sessions")
            ->assertUnauthorized();
    }

    /**
     * Завершённая сессия с персистнутыми итогами (агрегаты задач и длительность —
     * именно те значения, что отдаёт read-сторона, без пересчёта).
     */
    private function completedSession(User $student): Session
    {
        return Session::factory()->create([
            'student_id' => $student->getKey(),
            'status' => SessionStatus::Completed,
            'started_at' => now()->subMinutes(5),
            'ended_at' => now(),
            'duration_sec' => 300,
            'tasks_total' => 4,
            'tasks_completed' => 3,
        ]);
    }

    /**
     * N сессий для ученика — материал для пагинации истории.
     */
    private function historySessions(User $student, int $count): void
    {
        Session::factory()->count($count)->create([
            'student_id' => $student->getKey(),
            'status' => SessionStatus::Completed,
        ]);
    }
}
