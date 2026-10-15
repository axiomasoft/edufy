<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Durable worker inbox; results stay private here until the capture transition (C4.2 U4). */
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
