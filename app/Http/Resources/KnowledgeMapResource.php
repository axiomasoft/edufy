<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Identity\KnowledgeMap;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Запись карты знаний ученика. Отдаётся через ::collection(), поэтому Laravel сам
 * оборачивает ответ в {data:[...]}. Все поля — персистнутые, ничего не вычисляется.
 *
 * @mixin KnowledgeMap
 */
final class KnowledgeMapResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'discipline_id' => $this->discipline_id,
            'topic' => $this->topic,
            'subtopic' => $this->subtopic,
            'mastery' => $this->mastery,
            'sessions_count' => $this->sessions_count,
            'error_count' => $this->error_count,
            'error_patterns' => $this->error_patterns,
            'last_practiced_at' => $this->last_practiced_at?->toIso8601String(),
        ];
    }
}
