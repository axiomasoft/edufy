<?php

declare(strict_types=1);

namespace App\Actions\Session;

use App\Enums\AI\SessionStatus;
use App\Exceptions\Session\SessionAlreadyCompletedException;
use App\Jobs\Session\GenerateSessionReportJob;
use App\Models\AI\Session;
use App\Repositories\Session\SessionStoreRepository;
use App\Repositories\Student\StudentStoreRepository;
use Illuminate\Support\Facades\DB;

/**
 * Завершение ИИ-сессии и подчинённого ей урока.
 *
 * Инварианты (всё под одной транзакцией):
 *  1. Идемпотентность: завершить можно только активную сессию. Если переход active → completed
 *     недопустим (сессия уже completed/interrupted), бросаем SESSION_ALREADY_COMPLETED (409) —
 *     второго перехода и второго отчётного Job не будет.
 *  2. На обеих сущностях проставляем ended_at = now() и duration_sec = ended_at − started_at.
 *
 * Отчёт (GenerateSessionReportJob) диспатчим ПОСЛЕ коммита и только если сессия длилась
 * не меньше 3 минут (US-012: короткие сессии отчёт не получают).
 */
final readonly class EndSessionAction
{
    /**
     * Порог длительности сессии для генерации отчёта, секунды (US-012: < 3 мин — без отчёта).
     */
    private const int REPORT_MIN_DURATION_SEC = 180;

    public function __construct(
        private SessionStoreRepository $store,
        private StudentStoreRepository $studentStore,
    ) {}

    public function execute(Session $session): Session
    {
        $completed = DB::transaction(function () use ($session): Session {
            // FSM-гейт идемпотентности: переход в completed разрешён только из active.
            if (! $session->status->canTransitionTo(SessionStatus::Completed)) {
                throw new SessionAlreadyCompletedException;
            }

            $endedAt = now();
            $lesson = $session->lesson()->firstOrFail();

            $sessionDuration = (int) $session->started_at->diffInSeconds($endedAt, absolute: true);
            $lessonDuration = (int) $lesson->started_at->diffInSeconds($endedAt, absolute: true);

            $this->store->completeLesson(
                lesson: $lesson,
                endedAt: $endedAt,
                durationSec: $lessonDuration,
            );

            $completed = $this->store->complete(
                session: $session,
                endedAt: $endedAt,
                durationSec: $sessionDuration,
            );

            // Детерминированные счётчики профиля ученика растут в той же транзакции. Сюда мы
            // попадаем только после успешного FSM-перехода active → completed, поэтому
            // идемпотентный повторный end (бросает 409 выше) счётчики второй раз не двинет.
            $this->studentStore->bumpProgress(
                studentId: $completed->student_id,
                durationSec: $sessionDuration,
                endedAt: $endedAt,
            );

            return $completed;
        });

        // US-012: отчёт ставим в очередь только для сессий не короче 3 минут.
        if ($completed->duration_sec >= self::REPORT_MIN_DURATION_SEC) {
            GenerateSessionReportJob::dispatch(sessionId: $completed->getKey());
        }

        return $completed;
    }
}
