<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Run\ExecuteRunExecution;
use AiCore\Domain\Models\AiRunExecution;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;

final class ExecuteAiRunsCommand extends Command
{
    protected $signature = 'ai:runs:work {schoolId}';

    protected $description = 'Processes at most 100 durable AI executions for one school, without replaying uncertain calls.';

    public function handle(ExecuteRunExecution $worker, TenantContext $tenant): int
    {
        $schoolId = (string) $this->argument('schoolId');
        $count = $tenant->runFor(new TenantKey('school', $schoolId), function () use ($worker, $schoolId): int {
            $ids = AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)
                ->whereIn('state', [AiRunExecution::QUEUED, AiRunExecution::RUNNING, AiRunExecution::READY])->orderBy('updated_at')->limit(100)->pluck('id');
            foreach ($ids as $id) {
                $worker->execute($schoolId, (string) $id);
            }

            return $ids->count();
        });
        $this->info("Examined {$count} durable AI executions.");

        return self::SUCCESS;
    }
}
