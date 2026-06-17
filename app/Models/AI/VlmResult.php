<?php

declare(strict_types=1);

namespace App\Models\AI;

use App\Enums\AI\HintType;
use App\Enums\AI\VlmTriggerType;
use Database\Factories\AI\VlmResultFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Результат VLM-анализа тетради. Само изображение не хранится — только image_hash (для аудита)
 * и распознанный результат: текущий шаг, ошибки, рекомендованный тип подсказки.
 */
#[Table(name: 'ai_vlm_results')]
#[Fillable([
    'ai_session_id', 'triggered_at', 'trigger_type', 'image_hash', 'recognized_text',
    'current_step', 'progress_percent', 'errors', 'hint_type', 'pedagogy_tag',
    'vlm_confidence', 'vlm_latency_ms', 'raw_response',
])]
final class VlmResult extends Model
{
    /** @use HasFactory<VlmResultFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'triggered_at' => 'datetime',
            'trigger_type' => VlmTriggerType::class,
            'progress_percent' => 'integer',
            'errors' => 'array',
            'hint_type' => HintType::class,
            'vlm_confidence' => 'float',
            'vlm_latency_ms' => 'integer',
            'raw_response' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Session, $this> */
    public function aiSession(): BelongsTo
    {
        return $this->belongsTo(Session::class, 'ai_session_id');
    }
}
