<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Durable worker inbox. Results stay private here until the capture transition.
 *
 * @property string $id
 * @property string $school_id
 * @property string $task_id
 * @property string $agent_code
 * @property string $state
 * @property string $prompt
 * @property array|null $result
 * @property string|null $reason
 * @property CarbonImmutable|null $started_at
 * @property string|null $provider_attempt
 * @property string|null $provider_receipt
 * @property int|null $dispatch_fence
 */
#[Table(name: 'ai_run_executions')]
final class AiRunExecution extends Model
{
    use HasUuids;

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const READY = 'result_ready';

    public const UNCERTAIN = 'uncertain';

    public const PUBLISHED = 'published';

    public const RELEASED = 'released';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['result' => 'array', 'started_at' => 'immutable_datetime'];
    }
}
