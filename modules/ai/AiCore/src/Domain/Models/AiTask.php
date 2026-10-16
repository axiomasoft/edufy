<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use AiCore\Database\Factories\AiTaskFactory;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\Concerns\HasAiTaskWritePath;
use Carbon\CarbonImmutable;
use Edufy\Kernel\StateMachine\HasStateMachine;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string|null $operation_id
 * @property string|null $request_hash
 * @property string $agent_id
 * @property string $agent_code
 * @property string|null $school_id
 * @property string|null $reservation_id
 * @property string|null $credit_account_id
 * @property string|null $initiated_by
 * @property string|null $student_id
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property AiTaskStatus $status
 * @property string|null $error
 * @property bool $confirm_required
 * @property string|null $confirmed_by
 * @property CarbonImmutable|null $confirmed_at
 * @property string|null $rejected_reason
 * @property string|null $model
 * @property int|null $tokens_in
 * @property int|null $tokens_out
 * @property int|null $latency_ms
 * @property string $estimate
 * @property string $credits_cost
 * @property string|null $external_session_id
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'ai_tasks')]
final class AiTask extends Model
{
    /** @use HasFactory<AiTaskFactory> */
    use BelongsToTenant, HasAiTaskWritePath, HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'status' => AiTaskStatus::class,
            'confirm_required' => 'boolean',
            'estimate' => 'decimal:4',
            'credits_cost' => 'decimal:4',
            'confirmed_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): AiTaskFactory
    {
        return AiTaskFactory::new();
    }
}
