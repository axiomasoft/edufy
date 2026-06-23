<?php

declare(strict_types=1);

namespace App\Actions\Lesson;

use App\Enums\Lesson\LessonStatus;
use App\Exceptions\Lesson\LessonTransitionNotAllowedException;
use App\Models\Lesson\Lesson;
use App\Repositories\Lesson\LessonStoreRepository;
use Illuminate\Support\Facades\DB;

/**
 * Отмена урока родителем-опекуном.
 *
 * Инварианты (всё под одной транзакцией):
 *  1. Отменить можно только урок в отменяемом статусе — переход разрешён графом LessonStatus
 *     (scheduled → cancelled, active → cancelled). Из терминальных статусов
 *     (completed/missed/cancelled/interrupted) переход недопустим → 422.
 *  2. Проставляем status=cancelled, missed_reason=cancelled_by_parent и комментарий родителя.
 *  3. Пишем lifecycle-маркер в append-only ленту телеметрии урока (lsn_events).
 *
 * Пересчёт next_lesson_at для recurring/tutoring — отложен (см. open questions).
 */
final readonly class CancelLessonAction
{
    public function __construct(
        private LessonStoreRepository $store,
    ) {}

    public function execute(Lesson $lesson, ?string $missedComment): Lesson
    {
        return DB::transaction(function () use ($lesson, $missedComment): Lesson {
            // FSM-гейт: отмена разрешена только из scheduled/active. Иначе — 422.
            if (! $lesson->status->canTransitionTo(LessonStatus::Cancelled)) {
                throw new LessonTransitionNotAllowedException(
                    from: $lesson->status,
                    to: LessonStatus::Cancelled,
                );
            }

            $cancelled = $this->store->cancel(
                lesson: $lesson,
                missedComment: $missedComment,
            );

            $this->store->recordCancelledEvent(
                lesson: $cancelled,
                at: now(),
            );

            return $cancelled;
        });
    }
}
