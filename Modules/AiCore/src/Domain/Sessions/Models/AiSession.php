<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions\Models;

use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * @property string $id
 * @property string $student_id
 * @property string|null $school_id
 * @property string|null $class_id
 * @property string|null $discipline_id
 * @property string|null $kb_topic_id
 * @property string|null $cnt_module_id
 * @property RealtimeMediaMode|null $realtime_media_mode
 * @property string|null $external_session_id
 * @property string|null $ai_task_id
 * @property int $tasks_total
 * @property int $tasks_completed
 * @property int $hint_requests
 * @property int $self_corrections
 * @property string|null $attention_avg
 * @property string|null $llm_model
 * @property string|null $vlm_model
 * @property string|null $stt_provider
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $ended_at
 * @property int|null $duration_sec
 * @property AiSessionStatus $status
 * @property list<string> $disclosure_shown_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'ai_sessions')]
final class AiSession extends Model
{
    use BelongsToSchool, HasStateMachine, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'realtime_media_mode' => RealtimeMediaMode::class,
            'status' => AiSessionStatus::class,
            'attention_avg' => 'decimal:4',
            'tasks_total' => 'integer',
            'tasks_completed' => 'integer',
            'hint_requests' => 'integer',
            'self_corrections' => 'integer',
            'duration_sec' => 'integer',
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'disclosure_shown_at' => 'array',
        ];
    }
}
