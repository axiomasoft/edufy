<?php

declare(strict_types=1);

namespace App\Repositories\Report;

use App\Dto\Report\View\PeriodSummary;
use App\Dto\Report\View\SessionMetrics;
use App\Enums\Report\ReportPeriod;
use App\Models\AI\Session;
use App\Models\Identity\ParentLink;
use Carbon\CarbonImmutable;

/**
 * Read-side родительских отчётов. Видимость (владение учеником либо опекунство) решается в
 * контроллере (GuardianGuard / owner) ДО обращения сюда. Все выборки идут СТРОГО по персистнутым
 * структурным полям сессий (duration_sec, tasks_total, tasks_completed, hint_requests, status,
 * started_at/ended_at) — никакого сырого LLM-текста/транскрипта здесь не существует by design.
 */
final readonly class ReportReadRepository
{
    /**
     * Последняя ЗАВЕРШЁННАЯ (completed/interrupted) сессия ученика для сводки в /latest.
     * Активные не берём — по ним ещё нет итоговых метрик. null → у ученика нет завершённых сессий.
     */
    public function latestFinishedSession(string $studentId): ?Session
    {
        return Session::query()
            ->forStudent($studentId)
            ->finished()
            ->orderByDesc('ended_at')
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Агрегат за скользящее окно: число завершённых сессий и суммы их персистнутых счётчиков.
     * Считаем на стороне БД (sum/count) — без выгрузки строк и без вычислений из сырых данных.
     */
    public function summarizePeriod(string $studentId, ReportPeriod $period, CarbonImmutable $now): PeriodSummary
    {
        $query = Session::query()
            ->forStudent($studentId)
            ->finished()
            ->startedSince($period->since($now));

        return new PeriodSummary(
            period: $period,
            sessionsCount: (int) $query->clone()->count(),
            totalDurationSec: (int) $query->clone()->sum('duration_sec'),
            tasksTotal: (int) $query->clone()->sum('tasks_total'),
            tasksCompleted: (int) $query->clone()->sum('tasks_completed'),
        );
    }

    /**
     * Завершённая сессия по id для пост-сессионного отчёта (GenerateSessionReportAction).
     * Только finished — активные итоговых метрик ещё не имеют. null → нечего отчитывать.
     */
    public function finishedSession(string $sessionId): ?Session
    {
        return Session::query()
            ->whereKey($sessionId)
            ->finished()
            ->first();
    }

    /**
     * Структурная сводка одной завершённой сессии — те же персистнутые счётчики, что и /latest
     * (duration_sec, tasks_total, tasks_completed, hint_requests). Ни одного сырого LLM-поля.
     */
    public function sessionMetrics(Session $session): SessionMetrics
    {
        return new SessionMetrics(
            durationSec: (int) $session->duration_sec,
            tasksTotal: (int) $session->tasks_total,
            tasksCompleted: (int) $session->tasks_completed,
            hintRequests: (int) $session->hint_requests,
        );
    }

    /**
     * Опекун ученика для строки дашборда: основной (is_primary), иначе любой связанный.
     * parent_dashboards.parent_id — NOT NULL FK, поэтому без связи дашборд не строим (null).
     */
    public function dashboardGuardianId(string $studentId): ?string
    {
        return ParentLink::query()
            ->forStudent($studentId)
            ->orderByDesc('is_primary')
            ->value('parent_id');
    }
}
