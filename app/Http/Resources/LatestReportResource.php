<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\AI\Session;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Сводка ПОСЛЕДНЕЙ завершённой сессии для родителя. Anti-exfiltration: отдаём ТОЛЬКО
 * персистнутые структурные счётчики — ни task_text, ни транскрипта, ни имени/email.
 * hint_requests берём из персистнутого счётчика сессии (сумма hints_used фиксируется при
 * завершении). Метрики внимания/Edge-AI помечены 'unavailable' — Edge AI вне MVP, не нули.
 *
 * @mixin Session
 */
final class LatestReportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'session_id' => $this->id,
            'status' => $this->status->value,
            'started_at' => $this->started_at?->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
            'duration_sec' => $this->duration_sec,
            'tasks_total' => $this->tasks_total,
            'tasks_completed' => $this->tasks_completed,
            'hint_requests' => $this->hint_requests,
            'attention' => 'unavailable',
        ];
    }
}
