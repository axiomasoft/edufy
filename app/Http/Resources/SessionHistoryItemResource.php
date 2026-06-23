<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\AI\Session;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Элемент истории сессий ученика. Отдаётся через ::collection(paginator), поэтому Laravel
 * сам оборачивает ответ в {data:[...], links:{...}, meta:{...}}. Все поля — персистнутые.
 *
 * @mixin Session
 */
final class SessionHistoryItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'started_at' => $this->started_at?->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
            'duration_sec' => $this->duration_sec,
            'tasks_total' => $this->tasks_total,
            'tasks_completed' => $this->tasks_completed,
        ];
    }
}
