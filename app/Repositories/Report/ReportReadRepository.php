<?php

declare(strict_types=1);

namespace App\Repositories\Report;

use App\Dto\Report\View\PeriodSummary;
use App\Enums\Report\ReportPeriod;
use App\Models\AI\Session;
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
}
