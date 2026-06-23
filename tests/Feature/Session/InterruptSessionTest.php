<?php

declare(strict_types=1);

namespace Tests\Feature\Session;

use App\Actions\Session\InterruptSessionAction;
use App\Enums\AI\SessionStatus;
use App\Enums\Lesson\LessonEventType;
use App\Enums\Lesson\LessonStatus;
use App\Enums\Lesson\MissedReason;
use App\Jobs\Session\GenerateSessionReportJob;
use App\Models\AI\Session;
use App\Models\Lesson\Lesson;
use App\Models\Lesson\LessonEvent;
use App\Models\Lesson\LessonMedia;
use App\Models\User\User;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Прерывание занятия по техническому обрыву связи: доменный App\Actions\Session\InterruptSessionAction.
 * HTTP-поверхности нет (реальный триггер — WS reconnect-таймаут, вне scope), поэтому Action
 * вызываем напрямую через контейнер.
 *
 * Покрываем критерии приёмки: FSM active→interrupted на сессии и уроке, missed_reason=technical_issue,
 * ended_at/duration_sec (частичная длительность), записанный lsn_event; сохранность существующих
 * lsn_events/lsn_media (инвариант «медиа/события не теряются»); диспатч GenerateSessionReportJob
 * (отчёт по имеющимся данным); идемпотентность повторного прерывания (без второго перехода и без
 * второго Job).
 */
final class InterruptSessionTest extends TestCase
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

    public function test_interrupt_sets_interrupted_status_reason_and_partial_duration(): void
    {
        $student = User::factory()->create();
        // Сессия идёт 5 минут до обрыва — duration_sec должен отразить частичную длительность.
        [$session, $lesson] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        $this->interruptAction()->execute($session);

        // FSM-переход active → interrupted произошёл на ОБЕИХ сущностях.
        $session->refresh();
        $lesson->refresh();
        $this->assertSame(SessionStatus::Interrupted, $session->status);
        $this->assertSame(LessonStatus::Interrupted, $lesson->status);

        // Урок помечен технической причиной обрыва.
        $this->assertSame(MissedReason::TechnicalIssue, $lesson->missed_reason);

        // ended_at и частичная длительность (≈ 300с от started_at до обрыва) на обеих сущностях.
        $this->assertNotNull($session->ended_at);
        $this->assertNotNull($lesson->ended_at);
        $this->assertSame(300, $session->duration_sec);
        $this->assertSame(300, $lesson->duration_sec);
    }

    public function test_interrupt_records_lifecycle_event(): void
    {
        $student = User::factory()->create();
        [$session, $lesson] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        $this->interruptAction()->execute($session);

        // В append-only ленту урока дописан lifecycle-маркер прерывания.
        $this->assertDatabaseHas('lsn_events', [
            'lesson_id' => $lesson->getKey(),
            'ai_session_id' => $session->getKey(),
            'event_type' => LessonEventType::LessonInterrupted->value,
        ]);
    }

    public function test_existing_events_and_media_are_preserved(): void
    {
        $student = User::factory()->create();
        [$session, $lesson] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        // Урок успел накопить телеметрию и запись до обрыва — инвариант «медиа/события не теряются».
        $events = LessonEvent::factory()->count(3)->create([
            'lesson_id' => $lesson->getKey(),
            'ai_session_id' => $session->getKey(),
            'student_id' => $student->getKey(),
        ]);
        $media = LessonMedia::factory()->count(2)->create([
            'lesson_id' => $lesson->getKey(),
        ]);

        $this->interruptAction()->execute($session);

        // Все ранее накопленные события целы (плюс к ним дописан маркер прерывания).
        foreach ($events as $event) {
            $this->assertDatabaseHas('lsn_events', ['id' => $event->getKey()]);
        }

        // Существующих событий минимум 3 (исходные) — ни одно не удалено.
        $this->assertGreaterThanOrEqual(
            3,
            LessonEvent::query()->where('lesson_id', $lesson->getKey())->count(),
        );

        // Все медиа-записи целы.
        foreach ($media as $item) {
            $this->assertDatabaseHas('lsn_media', ['id' => $item->getKey()]);
        }
        $this->assertSame(
            2,
            LessonMedia::query()->where('lesson_id', $lesson->getKey())->count(),
        );
    }

    public function test_report_job_is_dispatched(): void
    {
        Bus::fake();

        $student = User::factory()->create();
        [$session] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        $this->interruptAction()->execute($session);

        // Отчёт по имеющимся данным ставится в очередь.
        Bus::assertDispatched(
            GenerateSessionReportJob::class,
            fn (GenerateSessionReportJob $job): bool => $job->sessionId === $session->getKey(),
        );
    }

    public function test_repeated_interrupt_is_idempotent_no_second_transition_or_job(): void
    {
        Bus::fake();

        $student = User::factory()->create();
        [$session, $lesson] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        // Первый interrupt переводит сессию и урок в interrupted и ставит один отчётный Job.
        $this->interruptAction()->execute($session);

        $session->refresh();
        $lesson->refresh();
        $firstEndedAt = $session->ended_at;
        $lessonFirstEndedAt = $lesson->ended_at;

        // Повторный interrupt уже завершённой сессии — но-оп: второго перехода нет.
        $this->interruptAction()->execute($session);

        $session->refresh();
        $lesson->refresh();
        $this->assertSame(SessionStatus::Interrupted, $session->status);
        $this->assertSame(LessonStatus::Interrupted, $lesson->status);

        // ended_at не переписан вторым переходом.
        $this->assertEquals($firstEndedAt, $session->ended_at);
        $this->assertEquals($lessonFirstEndedAt, $lesson->ended_at);

        // Отчётный Job диспатчился ровно один раз — повторный interrupt второго не ставит.
        Bus::assertDispatchedTimes(GenerateSessionReportJob::class, 1);
    }

    public function test_repeated_interrupt_does_not_add_second_lifecycle_event(): void
    {
        $student = User::factory()->create();
        [$session, $lesson] = $this->activeSession($student, startedAt: now()->subMinutes(5));

        $this->interruptAction()->execute($session);
        // Повторный вызов на уже прерванной сессии не должен дописать второй маркер прерывания.
        $this->interruptAction()->execute($session);

        $interruptedMarkers = LessonEvent::query()
            ->where('lesson_id', $lesson->getKey())
            ->where('event_type', LessonEventType::LessonInterrupted->value)
            ->count();

        $this->assertSame(1, $interruptedMarkers);
    }

    public function test_interrupt_on_completed_session_is_noop(): void
    {
        Bus::fake();

        $student = User::factory()->create();
        // Сессия и урок уже штатно завершены — interrupt не должен ничего менять.
        $lesson = Lesson::factory()->create([
            'student_id' => $student->getKey(),
            'status' => LessonStatus::Completed,
            'started_at' => now()->subMinutes(10),
            'ended_at' => now()->subMinutes(5),
            'duration_sec' => 300,
        ]);
        $session = Session::factory()->create([
            'lesson_id' => $lesson->getKey(),
            'student_id' => $student->getKey(),
            'discipline_id' => $lesson->discipline_id,
            'status' => SessionStatus::Completed,
            'started_at' => now()->subMinutes(10),
            'ended_at' => now()->subMinutes(5),
            'duration_sec' => 300,
        ]);
        $lesson->update(['ai_session_id' => $session->getKey()]);

        $this->interruptAction()->execute($session);

        // Терминальный статус не переписан в interrupted.
        $session->refresh();
        $lesson->refresh();
        $this->assertSame(SessionStatus::Completed, $session->status);
        $this->assertSame(LessonStatus::Completed, $lesson->status);

        // Ни отчётного Job, ни маркера прерывания.
        Bus::assertNotDispatched(GenerateSessionReportJob::class);
        $this->assertDatabaseMissing('lsn_events', [
            'lesson_id' => $lesson->getKey(),
            'event_type' => LessonEventType::LessonInterrupted->value,
        ]);
    }

    private function interruptAction(): InterruptSessionAction
    {
        return app(InterruptSessionAction::class);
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
