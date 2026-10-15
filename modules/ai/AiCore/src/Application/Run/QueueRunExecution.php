<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Domain\Models\AiRunExecution;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class QueueRunExecution
{
    public function execute(string $schoolId, string $taskId, string $prompt, string $agentCode): AiRunExecution
    {
        TenantKey::assertColumn(app(TenantContext::class), $schoolId);
        DB::transactionLevel() > 0 || throw new LogicException('Dispatch must commit atomically with its task.');
        strlen($prompt) <= 65536 || throw new LogicException('LLM prompt exceeds 64 KiB.');

        return AiRunExecution::query()->create([
            'school_id' => $schoolId, 'task_id' => $taskId, 'agent_code' => $agentCode,
            'prompt' => $prompt, 'state' => AiRunExecution::QUEUED,
        ]);
    }
}
