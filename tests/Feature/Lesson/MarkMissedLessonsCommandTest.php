<?php

declare(strict_types=1);

namespace Tests\Feature\Lesson;

use App\Enums\Lesson\LessonEventTrigger;
use App\Enums\Lesson\LessonEventType;
use App\Enums\Lesson\LessonStatus;
use App\Enums\Lesson\MissedReason;
use App\Models\Identity\StudentProfile;
use App\Models\Lesson\Lesson;
use App\Models\Lesson\LessonEvent;
use App\Models\User\User;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Авто-перевод просроченных плановых уроков в missed по таймауту: команда lessons:mark-missed.
 *
 * Покрываем критерии приёмки: scheduled старше окна (config edufy.lessons.missed_after_minutes)
 * → missed + reason=student_absent + lsn_event(system) + StudentProfile.streak_days=0;
 * scheduled в пределах окна НЕ трогается; active/completed/cancelled НЕ трогаются;
 * идемпотентность (повторный прогон не делает повторных переходов/событий); окно из config.
 */
final class MarkMissedLessonsCommandTest extends TestCase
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

    /**
     * Ученик с профилем (streak_days>0, чтобы было что обнулять) и его урок в нужном статусе,
     * с плановым временем относительно окна ожидания.
     *
     * @return array{0: User, 1: Lesson, 2: StudentProfile}
     */
    private function studentWithLesson(LessonStatus $status, CarbonInterface $scheduledAt): array
    {
        $student = User::factory()->create();

        $profile = StudentProfile::factory()->create([
            'student_id' => $student->getKey(),
            'streak_days' => 7,
        ]);

        $lesson = Lesson::factory()->create([
            'student_id' => $student->getKey(),
            'status' => $status,
            'scheduled_at' => $scheduledAt,
        ]);

        return [$student, $lesson, $profile];
    }

    public function test_scheduled_lesson_older_than_window_becomes_missed(): void
    {
        // Плановое время прошло более окна (15 мин) назад — урок просрочен.
        $window = (int) config('edufy.lessons.missed_after_minutes');
        [, $lesson, $profile] = $this->studentWithLesson(
            LessonStatus::Scheduled,
            now()->subMinutes($window + 1),
        );

        $this->artisan('lessons:mark-missed')->assertExitCode(0);

        // Урок переведён в missed с причиной student_absent.
        $fresh = $lesson->fresh();
        $this->assertSame(LessonStatus::Missed, $fresh->status);
        $this->assertSame(MissedReason::StudentAbsent, $fresh->missed_reason);

        // В append-only ленту записан lifecycle-маркер пропуска от фонового процесса.
        $event = LessonEvent::query()->where('lesson_id', $lesson->getKey())->sole();
        $this->assertSame(LessonEventType::LessonMissed, $event->event_type);
        $this->assertSame(LessonEventTrigger::System, $event->trigger_type);
        $this->assertSame($lesson->student_id, $event->student_id);

        // Серия занятий ученика обнулена — пропуск рвёт привычку.
        $this->assertSame(0, $profile->fresh()->streak_days);
    }

    public function test_scheduled_lesson_within_window_is_untouched(): void
    {
        // Плановое время прошло меньше окна назад — урок ещё ждём, не пропуск.
        $window = (int) config('edufy.lessons.missed_after_minutes');
        [, $lesson, $profile] = $this->studentWithLesson(
            LessonStatus::Scheduled,
            now()->subMinutes(max($window - 1, 0)),
        );

        $this->artisan('lessons:mark-missed')->assertExitCode(0);

        // Урок не тронут, событий нет, серия цела.
        $this->assertSame(LessonStatus::Scheduled, $lesson->fresh()->status);
        $this->assertNull($lesson->fresh()->missed_reason);
        $this->assertDatabaseMissing('lsn_events', ['lesson_id' => $lesson->getKey()]);
        $this->assertSame(7, $profile->fresh()->streak_days);
    }

    public function test_future_scheduled_lesson_is_untouched(): void
    {
        // Плановое время в будущем — окно ещё не наступило.
        [, $lesson] = $this->studentWithLesson(
            LessonStatus::Scheduled,
            now()->addDay(),
        );

        $this->artisan('lessons:mark-missed')->assertExitCode(0);

        $this->assertSame(LessonStatus::Scheduled, $lesson->fresh()->status);
        $this->assertDatabaseMissing('lsn_events', ['lesson_id' => $lesson->getKey()]);
    }

    /**
     * Не-scheduled уроки (active/completed/cancelled) не кандидаты на авто-missed,
     * даже если плановое время давно прошло.
     */
    public function test_non_scheduled_lessons_are_untouched(): void
    {
        $window = (int) config('edufy.lessons.missed_after_minutes');
        $past = now()->subMinutes($window + 100);

        foreach ([LessonStatus::Active, LessonStatus::Completed, LessonStatus::Cancelled] as $status) {
            [, $lesson, $profile] = $this->studentWithLesson($status, $past);

            $this->artisan('lessons:mark-missed')->assertExitCode(0);

            // Статус не изменён.
            $this->assertSame($status, $lesson->fresh()->status);
            // Событие missed не записано и серия не обнулена.
            $this->assertDatabaseMissing('lsn_events', [
                'lesson_id' => $lesson->getKey(),
                'event_type' => LessonEventType::LessonMissed->value,
            ]);
            $this->assertSame(7, $profile->fresh()->streak_days);
        }
    }

    /**
     * Идемпотентность: повторный прогон не делает повторных переходов и не плодит события —
     * уже переведённый в missed урок отсекается FSM-гейтом (терминальный статус).
     */
    public function test_command_is_idempotent_on_repeat_run(): void
    {
        $window = (int) config('edufy.lessons.missed_after_minutes');
        [, $lesson] = $this->studentWithLesson(
            LessonStatus::Scheduled,
            now()->subMinutes($window + 1),
        );

        $this->artisan('lessons:mark-missed')->assertExitCode(0);
        $this->artisan('lessons:mark-missed')->assertExitCode(0);

        // После двух прогонов — ровно один lifecycle-маркер пропуска.
        $this->assertSame(
            1,
            LessonEvent::query()
                ->where('lesson_id', $lesson->getKey())
                ->where('event_type', LessonEventType::LessonMissed->value)
                ->count(),
        );
        $this->assertSame(LessonStatus::Missed, $lesson->fresh()->status);
    }

    /**
     * Окно ожидания берётся из config: при увеличенном окне урок «вчера-1мин» уже не просрочен.
     */
    public function test_window_is_read_from_config(): void
    {
        // Урок просрочен на 20 минут.
        [, $lesson] = $this->studentWithLesson(
            LessonStatus::Scheduled,
            now()->subMinutes(20),
        );

        // Расширяем окно до 60 минут — урок попадает в окно ожидания, не пропуск.
        config()->set('edufy.lessons.missed_after_minutes', 60);

        $this->artisan('lessons:mark-missed')->assertExitCode(0);

        $this->assertSame(LessonStatus::Scheduled, $lesson->fresh()->status);

        // Сужаем окно до 10 минут — теперь тот же урок просрочен.
        config()->set('edufy.lessons.missed_after_minutes', 10);

        $this->artisan('lessons:mark-missed')->assertExitCode(0);

        $this->assertSame(LessonStatus::Missed, $lesson->fresh()->status);
    }
}
