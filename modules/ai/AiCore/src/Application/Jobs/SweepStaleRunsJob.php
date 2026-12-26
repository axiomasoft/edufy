<?php

declare(strict_types=1);

namespace AiCore\Application\Jobs;

use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Application\Run\MaintainRunLeases;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

final readonly class SweepStaleRunsJob
{
    public function __construct(
        private SettingsPort|false|null $settings = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function sweep(?string $schoolId = null): int
    {
        RuntimeOwnerAdmission::requireFor('ai.application.jobs.sweepstalerunsjob.sweep', 'ai');
        $tenant = RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class);
        if ($schoolId === null) {
            $schoolId = $tenant->key()->type === 'school' ? $tenant->key()->id : throw new InvalidArgumentException('Stale execution sweep requires an explicit school.');
        }

        return $tenant->runFor(new TenantKey('school', $schoolId), function () use ($schoolId): int {
            $minutes = RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(
                key: 'ai.task_running_timeout_minutes',
                scopeIds: ['school' => $schoolId],
            );
            if (! is_int($minutes) || $minutes < 1) {
                return 0;
            }

            $swept = 0;
            $legacy = 0;
            $cutoff = now()->subMinutes($minutes);
            AiTask::query()
                ->where('ai_tasks.school_id', $schoolId)
                ->where('status', AiTaskStatus::Running->value)
                ->where('started_at', '<=', $cutoff)
                ->orderBy('id')
                ->chunkById(100, function ($tasks) use (&$swept, &$legacy, $schoolId, $cutoff): void {
                    foreach ($tasks as $task) {
                        // Use the settlement lock order: execution -> task -> intent. Never free an active
                        // subject slot or money based on a timer while provider/capture outcome is unknown.
                        $swept += DB::transaction(function () use ($task, &$legacy, $schoolId, $cutoff): int {
                            $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)
                                ->where('task_id', $task->id)->lockForUpdate()->first();
                            if ($execution === null) {
                                $legacy++;

                                return 0;
                            }
                            if ($execution->state !== AiRunExecution::RUNNING) {
                                return 0;
                            }
                            $current = AiTask::query()->where('ai_tasks.school_id', $schoolId)->whereKey($task->id)->lockForUpdate()->first();
                            if ($current === null
                                || $current->status !== AiTaskStatus::Running
                                || $current->started_at === null
                                || $current->started_at->gt($cutoff)
                                || $execution->started_at?->gt($cutoff)
                            ) {
                                return 0;
                            }
                            $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)
                                ->where('task_id', $task->id)->lockForUpdate()->first();
                            if ($intent?->settlement_action !== null || MaintainRunLeases::withinWindow($execution, $intent)) {
                                return 0;
                            }
                            AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->whereKey($execution->id)
                                ->update(['state' => AiRunExecution::UNCERTAIN, 'reason' => 'stale_worker_operator_needed', 'updated_at' => now()]);

                            return 1;
                        });
                    }
                });
            if ($legacy > 0) {
                Log::warning('Stale AI tasks without execution retained for operator review.', ['school_id' => $schoolId, 'count' => $legacy]);
            }

            return $swept;
        });
    }
}
