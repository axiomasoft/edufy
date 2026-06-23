<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Enums\Lesson\TaskSource;
use App\Enums\Lesson\TaskStatus;
use App\Models\AI\Session;
use App\Models\Lesson\SessionTask;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Ручки задач ИИ-сессии (POST/PATCH /api/v1/sessions/{id}/tasks).
 *
 * Покрываем 8 критериев приёмки слайса: создание из текста условия (201), ограничение
 * источника по TaskSource, граф переходов статуса (легальные/нелегальные), фиксацию
 * completed_at при solved и проброс attempts/hints_used, а также разведение кодов
 * доступа — 401 гостю, 403 на чужую сессию, 404 на задачу не из этой сессии.
 *
 * Замечание по AC4: слайс бросает стандартный Laravel ValidationException, который рендерится
 * как HTTP 422 с телом {"message", "errors":{"status":[...]}}. Литерального кода
 * "VALIDATION_FAILED" в кодовой базе нет (кастомного обработчика ошибок нет), поэтому
 * нелегальный переход проверяем по реальному контракту: статус 422 + ошибка валидации на поле
 * status.
 */
final class SessionTaskTest extends TestCase
{
    use RefreshDatabase;

    /**
     * pgvector нужен миграциям (lib_embeddings) — без расширения схема не поднимется.
     */
    protected function beforeRefreshingDatabase(): void
    {
        $available = DB::connection()
            ->select("SELECT 1 FROM pg_available_extensions WHERE name = 'vector'");

        if ($available === []) {
            $this->markTestSkipped('pgvector недоступен: нужен образ pgvector/pgvector:pg16.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase обнуляет таблицу ролей — пересобираем классы ролей перед каждым тестом.
        $this->artisan('guard:sync-roles')->assertExitCode(0);
    }

    // --- AC1 + AC6: создание ---------------------------------------------------------------

    public function test_ученик_владелец_создаёт_задачу_из_текста_условия(): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);

        $response = $this->actingAs($owner)->postJson(
            "/api/v1/sessions/{$session->id}/tasks",
            ['task_text' => 'Реши уравнение 2x + 3 = 11', 'task_source' => TaskSource::StudentVoice->value],
        );

        $response
            ->assertCreated()
            ->assertJsonPath('data.ai_session_id', $session->id)
            ->assertJsonPath('data.assignment_id', null)
            ->assertJsonPath('data.status', TaskStatus::InProgress->value)
            ->assertJsonPath('data.task_text', 'Реши уравнение 2x + 3 = 11');

        $taskId = $response->json('data.task_id');
        $this->assertNotNull($taskId);

        $this->assertDatabaseHas('lsn_tasks', [
            'id' => $taskId,
            'ai_session_id' => $session->id,
            'assignment_id' => null,
            'status' => TaskStatus::InProgress->value,
            'task_source' => TaskSource::StudentVoice->value,
        ]);
    }

    // --- AC2: ограничение источника по TaskSource -----------------------------------------

    public function test_источник_ai_generated_допустим_при_создании(): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);

        $this->actingAs($owner)
            ->postJson("/api/v1/sessions/{$session->id}/tasks", [
                'task_text' => 'Задача от ИИ',
                'task_source' => TaskSource::AiGenerated->value,
            ])
            ->assertCreated()
            ->assertJsonPath('data.task_source', TaskSource::AiGenerated->value);
    }

    public function test_источник_student_photo_отклоняется_это_отдельный_фото_slice(): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);

        $this->actingAs($owner)
            ->postJson("/api/v1/sessions/{$session->id}/tasks", [
                'task_text' => 'Условие с фото',
                'task_source' => TaskSource::StudentPhoto->value,
            ])
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors('task_source');
    }

    public function test_создание_без_обязательных_полей_отклоняется(): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);

        $this->actingAs($owner)
            ->postJson("/api/v1/sessions/{$session->id}/tasks", [])
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['task_text', 'task_source']);
    }

    // --- AC3 + AC4: правка текста и граф переходов -----------------------------------------

    public function test_patch_правит_текст_условия_без_смены_статуса(): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);
        $task = SessionTask::factory()->create([
            'ai_session_id' => $session->id,
            'status' => TaskStatus::InProgress,
            'task_text' => 'Старый текст',
        ]);

        $this->actingAs($owner)
            ->patchJson("/api/v1/sessions/{$session->id}/tasks/{$task->id}", [
                'task_text' => 'Уточнённый текст условия',
            ])
            ->assertOk()
            ->assertJsonPath('data.task_text', 'Уточнённый текст условия')
            ->assertJsonPath('data.status', TaskStatus::InProgress->value);

        $this->assertDatabaseHas('lsn_tasks', [
            'id' => $task->id,
            'task_text' => 'Уточнённый текст условия',
            'status' => TaskStatus::InProgress->value,
        ]);
    }

    /**
     * Из in_progress задача уходит в любой из трёх исходов — это легальные рёбра графа.
     */
    #[DataProvider('legalTransitions')]
    public function test_легальный_переход_статуса_проходит(TaskStatus $target): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);
        $task = SessionTask::factory()->create([
            'ai_session_id' => $session->id,
            'status' => TaskStatus::InProgress,
        ]);

        $this->actingAs($owner)
            ->patchJson("/api/v1/sessions/{$session->id}/tasks/{$task->id}", [
                'status' => $target->value,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', $target->value);

        $this->assertDatabaseHas('lsn_tasks', [
            'id' => $task->id,
            'status' => $target->value,
        ]);
    }

    /**
     * @return array<string, array{0: TaskStatus}>
     */
    public static function legalTransitions(): array
    {
        return [
            'in_progress -> solved' => [TaskStatus::Solved],
            'in_progress -> abandoned' => [TaskStatus::Abandoned],
            'in_progress -> needs_review' => [TaskStatus::NeedsReview],
        ];
    }

    /**
     * Терминальные статусы назад/в сторону не ходят — 422 на нелегальном ребре.
     */
    #[DataProvider('illegalTransitions')]
    public function test_нелегальный_переход_статуса_отклоняется_422(TaskStatus $from, TaskStatus $target): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);
        $task = SessionTask::factory()->create([
            'ai_session_id' => $session->id,
            'status' => $from,
        ]);

        $this->actingAs($owner)
            ->patchJson("/api/v1/sessions/{$session->id}/tasks/{$task->id}", [
                'status' => $target->value,
            ])
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors('status');

        // Состояние задачи не должно измениться при отклонённом переходе.
        $this->assertDatabaseHas('lsn_tasks', [
            'id' => $task->id,
            'status' => $from->value,
        ]);
    }

    /**
     * @return array<string, array{0: TaskStatus, 1: TaskStatus}>
     */
    public static function illegalTransitions(): array
    {
        return [
            'solved -> in_progress' => [TaskStatus::Solved, TaskStatus::InProgress],
            'abandoned -> solved' => [TaskStatus::Abandoned, TaskStatus::Solved],
            'needs_review -> abandoned' => [TaskStatus::NeedsReview, TaskStatus::Abandoned],
        ];
    }

    // --- AC5: completed_at + attempts/hints_used ------------------------------------------

    public function test_переход_в_solved_фиксирует_completed_at_и_метрики(): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);
        $task = SessionTask::factory()->create([
            'ai_session_id' => $session->id,
            'status' => TaskStatus::InProgress,
            'completed_at' => null,
            'attempts' => 0,
            'hints_used' => 0,
        ]);

        $response = $this->actingAs($owner)
            ->patchJson("/api/v1/sessions/{$session->id}/tasks/{$task->id}", [
                'status' => TaskStatus::Solved->value,
                'attempts' => 3,
                'hints_used' => 2,
            ]);

        $response
            ->assertOk()
            ->assertJsonPath('data.status', TaskStatus::Solved->value)
            ->assertJsonPath('data.attempts', 3)
            ->assertJsonPath('data.hints_used', 2);

        $this->assertNotNull($response->json('data.completed_at'));

        $task->refresh();
        $this->assertNotNull($task->completed_at);
        $this->assertSame(3, $task->attempts);
        $this->assertSame(2, $task->hints_used);
    }

    /**
     * Не-solved исходы (abandoned/needs_review) — тоже терминальные, но временем завершения
     * не помечаются: completed_at заполняется только при solved. Иначе метрика «решено» врёт.
     */
    #[DataProvider('nonSolvedOutcomes')]
    public function test_переход_в_не_solved_исход_не_трогает_completed_at(TaskStatus $target): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);
        $task = SessionTask::factory()->create([
            'ai_session_id' => $session->id,
            'status' => TaskStatus::InProgress,
            'completed_at' => null,
        ]);

        $response = $this->actingAs($owner)
            ->patchJson("/api/v1/sessions/{$session->id}/tasks/{$task->id}", [
                'status' => $target->value,
            ]);

        $response
            ->assertOk()
            ->assertJsonPath('data.status', $target->value)
            ->assertJsonPath('data.completed_at', null);

        $task->refresh();
        $this->assertNull($task->completed_at);
    }

    /**
     * @return array<string, array{0: TaskStatus}>
     */
    public static function nonSolvedOutcomes(): array
    {
        return [
            'in_progress -> abandoned' => [TaskStatus::Abandoned],
            'in_progress -> needs_review' => [TaskStatus::NeedsReview],
        ];
    }

    /**
     * PATCH без status, только с метриками — статус остаётся прежним, attempts/hints_used
     * применяются. Проверяем, что ветка status не обязательна для правки полей.
     */
    public function test_patch_обновляет_метрики_без_смены_статуса(): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);
        $task = SessionTask::factory()->create([
            'ai_session_id' => $session->id,
            'status' => TaskStatus::InProgress,
            'attempts' => 0,
            'hints_used' => 0,
        ]);

        $this->actingAs($owner)
            ->patchJson("/api/v1/sessions/{$session->id}/tasks/{$task->id}", [
                'attempts' => 5,
                'hints_used' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', TaskStatus::InProgress->value)
            ->assertJsonPath('data.attempts', 5)
            ->assertJsonPath('data.hints_used', 1);

        $task->refresh();
        $this->assertSame(5, $task->attempts);
        $this->assertSame(1, $task->hints_used);
        $this->assertNull($task->completed_at);
    }

    /**
     * Идемпотентный PATCH тем же статусом — допустимый no-op (canTransitionTo разрешает
     * target === this). На терминальном solved повтор solved не должен падать 422.
     */
    public function test_повтор_того_же_статуса_допустим_как_no_op(): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);
        $task = SessionTask::factory()->create([
            'ai_session_id' => $session->id,
            'status' => TaskStatus::Solved,
        ]);

        $this->actingAs($owner)
            ->patchJson("/api/v1/sessions/{$session->id}/tasks/{$task->id}", [
                'status' => TaskStatus::Solved->value,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', TaskStatus::Solved->value);
    }

    /**
     * Отрицательные attempts/hints_used отсекаются формой (min:0) — это валидация поля,
     * а не графа: 422 на attempts.
     */
    public function test_отрицательные_метрики_отклоняются_валидацией(): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);
        $task = SessionTask::factory()->create([
            'ai_session_id' => $session->id,
            'status' => TaskStatus::InProgress,
        ]);

        $this->actingAs($owner)
            ->patchJson("/api/v1/sessions/{$session->id}/tasks/{$task->id}", [
                'attempts' => -1,
            ])
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors('attempts');
    }

    // --- AC6: 403 на чужую сессию ---------------------------------------------------------

    public function test_создание_в_чужой_сессии_запрещено_403(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);

        $this->actingAs($stranger)
            ->postJson("/api/v1/sessions/{$session->id}/tasks", [
                'task_text' => 'Чужой пытается создать задачу',
                'task_source' => TaskSource::StudentVoice->value,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('lsn_tasks', ['ai_session_id' => $session->id]);
    }

    public function test_правка_задачи_в_чужой_сессии_запрещена_403(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);
        $task = SessionTask::factory()->create([
            'ai_session_id' => $session->id,
            'status' => TaskStatus::InProgress,
        ]);

        $this->actingAs($stranger)
            ->patchJson("/api/v1/sessions/{$session->id}/tasks/{$task->id}", [
                'status' => TaskStatus::Solved->value,
            ])
            ->assertForbidden();
    }

    // --- AC7: 404 на задачу не из этой сессии ---------------------------------------------

    public function test_правка_задачи_из_другой_сессии_возвращает_404(): void
    {
        $owner = User::factory()->create();
        $ownSession = Session::factory()->create(['student_id' => $owner->id]);
        $otherSession = Session::factory()->create(['student_id' => $owner->id]);

        // Задача висит на otherSession, а в URL подставляем ownSession — в её пределах задачи нет.
        $foreignTask = SessionTask::factory()->create([
            'ai_session_id' => $otherSession->id,
            'status' => TaskStatus::InProgress,
        ]);

        $this->actingAs($owner)
            ->patchJson("/api/v1/sessions/{$ownSession->id}/tasks/{$foreignTask->id}", [
                'status' => TaskStatus::Solved->value,
            ])
            ->assertNotFound();
    }

    public function test_правка_несуществующей_задачи_в_своей_сессии_возвращает_404(): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);

        $this->actingAs($owner)
            ->patchJson("/api/v1/sessions/{$session->id}/tasks/" . fake()->uuid(), [
                'status' => TaskStatus::Solved->value,
            ])
            ->assertNotFound();
    }

    /**
     * Несуществующая сессия отдаётся как 403, а не 404 — осознанное решение контроллера:
     * не раскрывать наличие/отсутствие чужих сессий аутентифицированному пользователю.
     */
    public function test_создание_в_несуществующей_сессии_возвращает_403(): void
    {
        $owner = User::factory()->create();

        $this->actingAs($owner)
            ->postJson('/api/v1/sessions/' . fake()->uuid() . '/tasks', [
                'task_text' => 'Задача в никуда',
                'task_source' => TaskSource::StudentVoice->value,
            ])
            ->assertForbidden();
    }

    /**
     * Несуществующий case статуса отсекается формой (Enum-правило) ещё до графа переходов.
     */
    public function test_неизвестный_статус_отклоняется_валидацией_формы(): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);
        $task = SessionTask::factory()->create([
            'ai_session_id' => $session->id,
            'status' => TaskStatus::InProgress,
        ]);

        $this->actingAs($owner)
            ->patchJson("/api/v1/sessions/{$session->id}/tasks/{$task->id}", [
                'status' => 'teleported',
            ])
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors('status');
    }

    /**
     * Источник assignment приходит из привязки к домашке, а не из ad-hoc-ручки — форма его
     * не пропускает наравне со student_photo.
     */
    public function test_источник_assignment_отклоняется_при_создании(): void
    {
        $owner = User::factory()->create();
        $session = Session::factory()->create(['student_id' => $owner->id]);

        $this->actingAs($owner)
            ->postJson("/api/v1/sessions/{$session->id}/tasks", [
                'task_text' => 'Условие из домашки',
                'task_source' => TaskSource::Assignment->value,
            ])
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors('task_source');
    }

    // --- AC8: 401 гостю -------------------------------------------------------------------

    public function test_гость_не_может_создать_задачу_401(): void
    {
        $session = Session::factory()->create();

        $this->postJson("/api/v1/sessions/{$session->id}/tasks", [
            'task_text' => 'Без аутентификации',
            'task_source' => TaskSource::StudentVoice->value,
        ])->assertUnauthorized();
    }

    public function test_гость_не_может_править_задачу_401(): void
    {
        $session = Session::factory()->create();
        $task = SessionTask::factory()->create([
            'ai_session_id' => $session->id,
            'status' => TaskStatus::InProgress,
        ]);

        $this->patchJson("/api/v1/sessions/{$session->id}/tasks/{$task->id}", [
            'status' => TaskStatus::Solved->value,
        ])->assertUnauthorized();
    }
}
