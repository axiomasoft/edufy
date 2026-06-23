<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\AI\Session;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ответ на завершение ИИ-сессии: итоговый статус и длительность сессии и урока.
 * ended_at/duration_sec заполнены EndSessionAction на обеих сущностях.
 *
 * @mixin Session
 */
final class SessionEndResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'ended_at' => $this->ended_at?->toIso8601String(),
            'duration_sec' => $this->duration_sec,
            'lesson' => [
                'id' => $this->lesson->id,
                'status' => $this->lesson->status->value,
                'ended_at' => $this->lesson->ended_at?->toIso8601String(),
                'duration_sec' => $this->lesson->duration_sec,
            ],
        ];
    }
}
