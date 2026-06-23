<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Enums\Lesson\LessonEventTrigger;
use App\Enums\Lesson\LessonEventType;
use App\Enums\Lesson\LessonStatus;
use App\Enums\Lesson\MissedReason;
use App\Models\Identity\ParentLink;
use App\Models\Lesson\Lesson;
use App\Models\Lesson\LessonEvent;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Отмена урока родителем-опекуном: POST /api/v1/lessons/{lesson}/cancel.
 *
 * Покрываем критерии приёмки: опекун отменяет scheduled (и active) урок → cancelled
 * с причиной cancelled_by_parent, комментарием и записью lsn_event; конверт {data};
 * нелегальный переход из терминального статуса → 422; чужой родитель → 403 NOT_GUARDIAN;
 * гость → 401.
 */
final class CancelLessonTest extends TestCase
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

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase очищает таблицу roles — синхронизируем классы ролей в каждом тесте.
        $this->artisan('guard:sync-roles')->assertExitCode(0);
    }

    /**
     * Опекун ученика + урок этого ученика в нужном статусе.
     *
     * @return array{0: User, 1: Lesson}
     */
    private function guardianWithLesson(LessonStatus $status): array
    {
        $student = User::factory()->create();
        $parent = User::factory()->create();

        ParentLink::factory()->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
        ]);

        $lesson = Lesson::factory()->create([
            'student_id' => $student->getKey(),
            'status' => $status,
            'scheduled_at' => now()->addDay(),
        ]);

        return [$parent, $lesson];
    }

    public function test_guardian_cancels_scheduled_lesson(): void
    {
        [$parent, $lesson] = $this->guardianWithLesson(LessonStatus::Scheduled);

        $response = $this->actingAs($parent)->postJson(
            "/api/v1/lessons/{$lesson->getKey()}/cancel",
            ['missed_comment' => 'Заболел, переносим'],
        );

        $response->assertOk();

        // Конверт {data: ...} (API_Endpoints §1): поля под ключом data.
        $response
            ->assertJsonPath('data.id', $lesson->getKey())
            ->assertJsonPath('data.status', LessonStatus::Cancelled->value)
            ->assertJsonPath('data.missed_reason', MissedReason::CancelledByParent->value)
            ->assertJsonPath('data.missed_comment', 'Заболел, переносим');

        // Урок реально переведён в cancelled с причиной и комментарием.
        $fresh = $lesson->fresh();
        $this->assertSame(LessonStatus::Cancelled, $fresh->status);
        $this->assertSame(MissedReason::CancelledByParent, $fresh->missed_reason);
        $this->assertSame('Заболел, переносим', $fresh->missed_comment);

        // В append-only ленту записан lifecycle-маркер отмены.
        $event = LessonEvent::query()->where('lesson_id', $lesson->getKey())->sole();
        $this->assertSame(LessonEventType::LessonCancelled, $event->event_type);
        $this->assertSame(LessonEventTrigger::Parent, $event->trigger_type);
        $this->assertSame($lesson->student_id, $event->student_id);
    }

    public function test_guardian_cancels_active_lesson(): void
    {
        [$parent, $lesson] = $this->guardianWithLesson(LessonStatus::Active);

        $response = $this->actingAs($parent)->postJson(
            "/api/v1/lessons/{$lesson->getKey()}/cancel",
            [],
        );

        $response->assertOk()
            ->assertJsonPath('data.status', LessonStatus::Cancelled->value)
            ->assertJsonPath('data.missed_reason', MissedReason::CancelledByParent->value)
            ->assertJsonPath('data.missed_comment', null);

        $this->assertSame(LessonStatus::Cancelled, $lesson->fresh()->status);
        $this->assertDatabaseHas('lsn_events', [
            'lesson_id' => $lesson->getKey(),
            'event_type' => LessonEventType::LessonCancelled->value,
        ]);
    }

    public function test_illegal_transition_from_completed_returns_422(): void
    {
        [$parent, $lesson] = $this->guardianWithLesson(LessonStatus::Completed);

        $response = $this->actingAs($parent)->postJson(
            "/api/v1/lessons/{$lesson->getKey()}/cancel",
            [],
        );

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'LESSON_TRANSITION_NOT_ALLOWED');

        // Урок остался completed, lsn_event не записан.
        $this->assertSame(LessonStatus::Completed, $lesson->fresh()->status);
        $this->assertDatabaseMissing('lsn_events', [
            'lesson_id' => $lesson->getKey(),
        ]);
    }

    public function test_non_guardian_parent_is_forbidden(): void
    {
        // Урок чужого ученика: opекунской связи у этого родителя нет.
        $student = User::factory()->create();
        $stranger = User::factory()->create();
        $lesson = Lesson::factory()->create([
            'student_id' => $student->getKey(),
            'status' => LessonStatus::Scheduled,
        ]);

        $response = $this->actingAs($stranger)->postJson(
            "/api/v1/lessons/{$lesson->getKey()}/cancel",
            [],
        );

        $response->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_GUARDIAN');

        // Урок не тронут.
        $this->assertSame(LessonStatus::Scheduled, $lesson->fresh()->status);
    }

    public function test_guest_is_unauthorized(): void
    {
        $lesson = Lesson::factory()->create([
            'status' => LessonStatus::Scheduled,
        ]);

        $response = $this->postJson(
            "/api/v1/lessons/{$lesson->getKey()}/cancel",
            [],
        );

        $response->assertUnauthorized();

        $this->assertSame(LessonStatus::Scheduled, $lesson->fresh()->status);
    }
}
