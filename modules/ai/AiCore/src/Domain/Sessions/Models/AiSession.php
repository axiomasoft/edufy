<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions\Models;

use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\StateMachine\HasStateMachine;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string|null $initiated_by
 * @property array<string, mixed>|null $learning_context
 * @property int $learning_context_revision
 * @property string|null $start_fingerprint
 * @property array<string, mixed>|null $voice_continuity
 * @property string|null $closure_claim_id
 * @property string|null $closure_operation_id
 * @property string $closure_state
 * @property array<string, mixed>|null $closure_snapshot
 * @property array<string, mixed>|null $closure_request
 * @property CarbonImmutable|null $closure_finalized_at
 * @property int $closure_attempts
 * @property CarbonImmutable|null $closure_retry_at
 * @property string|null $closure_error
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
    use BelongsToTenant, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected $hidden = ['start_fingerprint', 'voice_continuity'];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'realtime_media_mode' => RealtimeMediaMode::class,
            'status' => AiSessionStatus::class,
            'learning_context' => 'array',
            'learning_context_revision' => 'integer',
            'voice_continuity' => 'encrypted:array',
            'attention_avg' => 'decimal:4',
            'tasks_total' => 'integer',
            'tasks_completed' => 'integer',
            'hint_requests' => 'integer',
            'self_corrections' => 'integer',
            'duration_sec' => 'integer',
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'disclosure_shown_at' => 'array',
            'closure_snapshot' => 'array',
            'closure_request' => 'array',
            'closure_finalized_at' => 'immutable_datetime',
            'closure_retry_at' => 'immutable_datetime',
            'closure_attempts' => 'integer',
        ];
    }
}
