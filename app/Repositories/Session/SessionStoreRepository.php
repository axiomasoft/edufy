<?php

declare(strict_types=1);

namespace App\Repositories\Session;

use App\Enums\AI\SessionStatus;
use App\Enums\Lesson\LessonStatus;
use App\Models\AI\Session;
use App\Models\Lesson\Lesson;
use Carbon\CarbonInterface;

/**
 * Write-side завершения ИИ-сессии и подчинённого ей урока. Транзакцией не владеет —
 * работает внутри транзакции Action (EndSessionAction). FSM-переход и расчёт длительности
 * решает Action; репозиторий лишь пишет вычисленные поля в строки.
 */
final readonly class SessionStoreRepository
{
    /**
     * Завершает сессию: статус completed, ended_at и duration_sec (секунды от started_at).
     */
    public function complete(Session $session, CarbonInterface $endedAt, int $durationSec): Session
    {
        $session->update([
            'status' => SessionStatus::Completed,
            'ended_at' => $endedAt,
            'duration_sec' => $durationSec,
        ]);

        return $session;
    }

    /**
     * Прерывает сессию по техническому обрыву: статус interrupted, ended_at и duration_sec
     * (частичная длительность от started_at до обрыва). Существующие метрики/строки не трогаем.
     */
    public function interrupt(Session $session, CarbonInterface $endedAt, int $durationSec): Session
    {
        $session->update([
            'status' => SessionStatus::Interrupted,
            'ended_at' => $endedAt,
            'duration_sec' => $durationSec,
        ]);

        return $session;
    }

    /**
     * Завершает урок: статус completed, ended_at и duration_sec (секунды от started_at).
     */
    public function completeLesson(Lesson $lesson, CarbonInterface $endedAt, int $durationSec): Lesson
    {
        $lesson->update([
            'status' => LessonStatus::Completed,
            'ended_at' => $endedAt,
            'duration_sec' => $durationSec,
        ]);

        return $lesson;
    }
}
