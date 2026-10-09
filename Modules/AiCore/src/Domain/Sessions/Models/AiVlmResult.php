<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions\Models;

use AiCore\Domain\Sessions\Enums\VlmTriggerType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Edufy\Kernel\Lifecycle\PersonalData;

/**
 * @property string $id
 * @property string $ai_session_id
 * @property CarbonImmutable $triggered_at
 * @property VlmTriggerType $trigger_type
 * @property string|null $image_hash
 * @property string|null $recognized_text
 * @property string|null $current_step
 * @property int|null $progress_percent
 * @property array<string, mixed>|null $errors
 * @property string|null $hint_type
 * @property string|null $pedagogy_tag
 * @property string|null $vlm_confidence
 * @property int|null $vlm_latency_ms
 * @property array<string, mixed>|null $raw_response
 * @property CarbonImmutable|null $created_at
 */
#[PersonalData(subject: 'student_id', via: 'ai_vlm_session')]
#[Table(name: 'ai_vlm_results')]
final class AiVlmResult extends Model
{
    use HasUuids;

    public const ?string UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'trigger_type' => VlmTriggerType::class,
            'errors' => 'array',
            'raw_response' => 'array',
            'progress_percent' => 'integer',
            'vlm_latency_ms' => 'integer',
            'vlm_confidence' => 'decimal:4',
            'triggered_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
