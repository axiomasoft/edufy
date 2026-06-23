<?php

declare(strict_types=1);

namespace App\Actions\Session;

use App\Enums\AI\SessionStatus;
use App\Jobs\Session\GenerateSessionReportJob;
use App\Models\AI\Session;
use App\Repositories\Lesson\LessonStoreRepository;
use App\Repositories\Session\SessionStoreRepository;
use Illuminate\Support\Facades\DB;

/**
 * Прерывание ИИ-сессии и подчинённого ей урока по техническому обрыву связи
 * (Нештатные сценарии §3, API_Endpoints §4.3: reconnect > 30с → interrupted).
 *
 * Доменный переход active → interrupted. Реальный триггер — WS reconnect-таймаут — вызовет
 * этот Action позже; здесь строим только домен. Инварианты (всё под одной транзакцией):
 *  1. Lesson active → interrupted (missed_reason = technical_issue) и Session active → interrupted.
 *  2. На обеих сущностях ended_at = now() и duration_sec = ended_at − started_at — ЧАСТИЧНАЯ
 *     длительность до обрыва.
 *  3. Существующие lsn_events / lsn_media НЕ удаляются и не трогаются — инвариант «медиа и
 *     события не теряются»: прерванный урок сохраняет всё, что успел накопить. В ленту лишь
 *     ДОПИСЫВАЕТСЯ lifecycle-маркер прерывания.
 *
 * Идемпотентность: повторный interrupt на уже завершённой (completed/interrupted) сессии —
 * НО-ОП. WS-таймаут может прилететь уже после штатного завершения (доброкачественная гонка),
 * поэтому это не ошибка клиента: FSM-гейт active → interrupted не проходит → второго перехода
 * и второго отчётного Job не будет, возвращаем сессию как есть.
 *
 * Отчёт (GenerateSessionReportJob — тот же, что из EndSessionAction) диспатчим ПОСЛЕ коммита:
 * «отчёт по имеющимся данным». Порог < 3 мин для штатного завершения здесь не применяем —
 * у прерванной сессии данные уже есть и должны попасть в родительский дашборд.
 */
final readonly class InterruptSessionAction
{
    public function __construct(
        private SessionStoreRepository $store,
        private LessonStoreRepository $lessonStore,
    ) {}

    public function execute(Session $session): Session
    {
        $interrupted = DB::transaction(function () use ($session): ?Session {
            // FSM-гейт идемпотентности: прерывание разрешено только из active. Уже завершённая
            // (completed/interrupted) сессия — но-оп, второго перехода не делаем.
            if (! $session->status->canTransitionTo(SessionStatus::Interrupted)) {
                return null;
            }

            $endedAt = now();
            $lesson = $session->lesson()->firstOrFail();

            $sessionDuration = (int) $session->started_at->diffInSeconds($endedAt, absolute: true);
            $lessonDuration = (int) $lesson->started_at->diffInSeconds($endedAt, absolute: true);

            $this->lessonStore->interrupt(
                lesson: $lesson,
                endedAt: $endedAt,
                durationSec: $lessonDuration,
            );

            $this->lessonStore->recordInterruptedEvent(
                lesson: $lesson,
                at: $endedAt,
            );

            return $this->store->interrupt(
                session: $session,
                endedAt: $endedAt,
                durationSec: $sessionDuration,
            );
        });

        // Но-оп при повторном прерывании: второго отчёта не диспатчим.
        if ($interrupted === null) {
            return $session;
        }

        // Отчёт по имеющимся данным ставим в очередь после коммита — данные у прерванной
        // сессии уже есть.
        GenerateSessionReportJob::dispatch(sessionId: $interrupted->getKey());

        return $interrupted;
    }
}
