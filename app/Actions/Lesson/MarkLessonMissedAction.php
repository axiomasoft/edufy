<?php

declare(strict_types=1);

namespace App\Actions\Lesson;

use App\Enums\Lesson\LessonStatus;
use App\Models\Lesson\Lesson;
use App\Repositories\Lesson\LessonReadRepository;
use App\Repositories\Lesson\LessonStoreRepository;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Авто-перевод просроченных плановых уроков в missed по истечении окна ожидания.
 * Вызывается из команды lessons:mark-missed (scheduler).
 *
 * Инварианты (вся пачка под одной транзакцией):
 *  1. Кандидаты — только scheduled-уроки, чьё плановое время + окно прошло (читает
 *     LessonReadRepository::overdueScheduled). Уроки в пределах окна и не-scheduled
 *     (active/completed/cancelled/interrupted/missed) сюда не попадают.
 *  2. FSM-гейт graphа LessonStatus (scheduled → missed) проверяется на каждом уроке —
 *     отсюда идемпотентность: уже переведённый урок не пройдёт canTransitionTo и будет
 *     пропущен (повторный прогон не делает повторных переходов и событий).
 *  3. На каждый переход: status=missed, missed_reason=student_absent, маркер в lsn_events
 *     (trigger=system) и обнуление серии ученика (StudentProfile.streak_days=0).
 *
 * Реальная доставка уведомления родителю и пересчёт next_lesson_at для recurring
 * (TutorSchedule) — отложены (external/вне MVP, см. open questions). Факт пропуска фиксирует
 * lsn_events.
 */
final readonly class MarkLessonMissedAction
{
    public function __construct(
        private LessonReadRepository $read,
        private LessonStoreRepository $store,
    ) {}

    /**
     * @return int число фактически переведённых в missed уроков
     */
    public function execute(CarbonInterface $before): int
    {
        return DB::transaction(function () use ($before): int {
            $candidates = $this->read->overdueScheduled(before: $before);

            $missedCount = 0;

            foreach ($candidates as $lesson) {
                if (! $lesson->status->canTransitionTo(LessonStatus::Missed)) {
                    continue;
                }

                $this->markOne(lesson: $lesson);
                $missedCount++;
            }

            return $missedCount;
        });
    }

    private function markOne(Lesson $lesson): void
    {
        $missed = $this->store->markMissed(lesson: $lesson);

        $this->store->recordMissedEvent(
            lesson: $missed,
            at: now(),
        );

        $this->store->resetStudentStreak(studentId: $missed->student_id);
    }
}
