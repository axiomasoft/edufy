<?php

declare(strict_types=1);

namespace App\Dto\Report\View;

use App\Enums\Report\ReportPeriod;

/**
 * Агрегат родительского отчёта за окно. Собирается репозиторием из персистнутых счётчиков
 * сессий (duration_sec, tasks_total, tasks_completed) — ни одного сырого LLM-поля.
 * Метрики внимания/Edge-AI сюда не входят: они помечаются 'unavailable' уже в Resource.
 */
final readonly class PeriodSummary
{
    public function __construct(
        public ReportPeriod $period,
        public int $sessionsCount,
        public int $totalDurationSec,
        public int $tasksTotal,
        public int $tasksCompleted,
    ) {}
}
