<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\AI\CrisisEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Кризис-событие в админ-очереди ревью (F-SAFE-1). Доступ только у супер-админа (гейтится
 * в контроллере), поэтому здесь выводим минимально необходимый для вердикта фрагмент.
 *
 * @mixin CrisisEvent
 */
final class CrisisEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->getKey(),
            'student_id' => $this->student_id,
            'detected_at' => $this->detected_at?->toIso8601String(),
            'trigger_source' => $this->trigger_source?->value,
            'category' => $this->category?->value,
            'confidence' => $this->confidence,
            'transcript_fragment' => $this->transcript_fragment,
            'action_taken' => $this->action_taken?->value,
            'reviewed_by' => $this->reviewed_by,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'review_verdict' => $this->review_verdict?->value,
            'notes' => $this->notes,
        ];
    }
}
