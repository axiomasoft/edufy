<?php

declare(strict_types=1);

namespace App\Repositories\Lesson;

use App\Enums\Lesson\LessonEventTrigger;
use App\Enums\Lesson\LessonEventType;
use App\Enums\Lesson\LessonStatus;
use App\Enums\Lesson\MissedReason;
use App\Models\Identity\StudentProfile;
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

    /**
     * Прерывает урок по техническому обрыву связи: статус interrupted, причина technical_issue,
     * ended_at и duration_sec (частичная длительность до обрыва). Медиа/события не трогаем —
     * инвариант «медиа не теряются»: прерванный урок сохраняет всё, что успел накопить.
     */
    public function interrupt(Lesson $lesson, CarbonInterface $endedAt, int $durationSec): Lesson
    {
        $lesson->update([
            'status' => LessonStatus::Interrupted,
            'missed_reason' => MissedReason::TechnicalIssue,
            'ended_at' => $endedAt,
            'duration_sec' => $durationSec,
        ]);

        return $lesson;
    }

    /**
     * Пишет lifecycle-маркер прерывания в append-only ленту телеметрии урока (lsn_events).
     * Триггер system — обрыв детектирует фоновый процесс (WS reconnect-таймаут), а не человек.
     */
    public function recordInterruptedEvent(Lesson $lesson, CarbonInterface $at): LessonEvent
    {
        return LessonEvent::query()->create([
            'lesson_id' => $lesson->getKey(),
            'ai_session_id' => $lesson->ai_session_id,
            'student_id' => $lesson->student_id,
            'ts' => $at,
            'event_type' => LessonEventType::LessonInterrupted,
            'trigger_type' => LessonEventTrigger::System,
        ]);
    }

    /**
     * Авто-пропуск урока по таймауту: статус missed, причина student_absent (ученик
     * не вышел на занятие в окно ожидания).
     */
    public function markMissed(Lesson $lesson): Lesson
    {
        $lesson->update([
            'status' => LessonStatus::Missed,
            'missed_reason' => MissedReason::StudentAbsent,
        ]);

        return $lesson;
    }

    /**
     * Пишет lifecycle-маркер авто-пропуска в append-only ленту телеметрии урока.
     * Триггер system — событие породил фоновый процесс (scheduler), а не человек.
     */
    public function recordMissedEvent(Lesson $lesson, CarbonInterface $at): LessonEvent
    {
        return LessonEvent::query()->create([
            'lesson_id' => $lesson->getKey(),
            'ai_session_id' => $lesson->ai_session_id,
            'student_id' => $lesson->student_id,
            'ts' => $at,
            'event_type' => LessonEventType::LessonMissed,
            'trigger_type' => LessonEventTrigger::System,
        ]);
    }

    /**
     * Обнуляет серию занятий ученика (streak_days=0) — пропуск рвёт ежедневную привычку.
     * Профиль ученика 1:1 с users (PK=student_id); если профиля ещё нет — нечего сбрасывать.
     */
    public function resetStudentStreak(string $studentId): void
    {
        StudentProfile::query()
            ->whereKey($studentId)
            ->update(['streak_days' => 0]);
    }
}
