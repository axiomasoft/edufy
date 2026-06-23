<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Dto\Report\View\PeriodSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Агрегат родительского отчёта за окно. Все числа — суммы персистнутых счётчиков завершённых
 * сессий, никакого сырого LLM-контента. Внимание/Edge-AI помечены 'unavailable' (вне MVP),
 * а не 0 — чтобы фронт отличал «нет данных» от «нулевое значение».
 *
 * @mixin PeriodSummary
 */
final class PeriodReportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'period' => $this->period->value,
            'sessions_count' => $this->sessionsCount,
            'total_duration_sec' => $this->totalDurationSec,
            'tasks_total' => $this->tasksTotal,
            'tasks_completed' => $this->tasksCompleted,
            'attention' => 'unavailable',
        ];
    }
}
