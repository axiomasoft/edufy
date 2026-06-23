<?php

declare(strict_types=1);

namespace App\Repositories\Lesson;

use App\Enums\Lesson\LessonEventTrigger;
use App\Enums\Lesson\LessonEventType;
use App\Enums\Lesson\LessonStatus;
use App\Enums\Lesson\MissedReason;
use App\Models\Lesson\Lesson;
use App\Models\Lesson\LessonEvent;
use Carbon\CarbonInterface;

/**
 * Write-side урока. Транзакцией не владеет — работает внутри транзакции Action.
 * FSM-гейт и бизнес-решения принимает Action; репозиторий лишь пишет строки.
 */
final readonly class LessonStoreRepository
{
    /**
     * Отменяет урок: статус cancelled, причина cancelled_by_parent и комментарий родителя.
     */
    public function cancel(Lesson $lesson, ?string $missedComment): Lesson
    {
        $lesson->update([
            'status' => LessonStatus::Cancelled,
            'missed_reason' => MissedReason::CancelledByParent,
            'missed_comment' => $missedComment,
        ]);

        return $lesson;
    }

    /**
     * Пишет lifecycle-маркер отмены в append-only ленту телеметрии урока (lsn_events).
     */
    public function recordCancelledEvent(Lesson $lesson, CarbonInterface $at): LessonEvent
    {
        return LessonEvent::query()->create([
            'lesson_id' => $lesson->getKey(),
            'ai_session_id' => $lesson->ai_session_id,
            'student_id' => $lesson->student_id,
            'ts' => $at,
            'event_type' => LessonEventType::LessonCancelled,
            'trigger_type' => LessonEventTrigger::Parent,
        ]);
    }
}
