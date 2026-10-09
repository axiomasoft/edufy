<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $task_id
 * @property string $agent_code
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string|null $credit_account_id
 * @property string|null $initiated_by
 * @property string $estimate
 * @property CarbonImmutable $started_at
 * @property string|null $contour
 * @property CarbonImmutable|null $reservation_escalated_at
 */
#[Table(name: 'ai_task_slots')]
final class AiTaskSlot extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'task_id';

    protected $keyType = 'string';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'estimate' => 'decimal:4',
            'started_at' => 'immutable_datetime',
            'reservation_escalated_at' => 'immutable_datetime',
        ];
    }
}
