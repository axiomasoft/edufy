<?php

declare(strict_types=1);

namespace AiCore\Application\Jobs;

use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Illuminate\Support\Facades\DB;
use AiCore\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class SweepStaleRunsJob
{
    public function __construct(
        private SettingsPort|false|null $settings = null,
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function sweep(?string $schoolId = null): int
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.jobs.sweepstalerunsjob.sweep');
        $swept = 0;
        $runner = function (?string $school) use (&$swept): void {
            $minutes = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \AiCore\Application\Ports\Platform\SettingsPort::class)->resolve(
                key: 'ai.task_running_timeout_minutes',
                scopeIds: $school === null ? [] : ['school' => $school],
            );
            if (! is_int($minutes) || $minutes < 1) {
                return;
            }

            $cutoff = now()->subMinutes($minutes);
            AiTask::query()
                ->when($school !== null, fn ($query) => $query->where('school_id', $school))
                ->where('status', AiTaskStatus::Running->value)
                ->where('started_at', '<=', $cutoff)
                ->orderBy('id')
                ->chunkById(100, function ($tasks) use (&$swept): void {
                    foreach ($tasks as $task) {
                        DB::transaction(function () use ($task, &$swept): void {
                            $current = AiTask::query()->whereKey($task->id)->lockForUpdate()->first();
                            if ($current === null
                                || $current->status !== AiTaskStatus::Running
                                || $current->started_at === null
                            ) {
                                return;
                            }

                            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
                                edge: 'task.timeout',
                                subjectType: 'ai_task',
                                subjectId: (string) $current->id,
                                actorId: null,
                                payload: ['error' => 'timeout'],
                            );
                            $swept++;
                        });
                    }
                });
        };

        if ($schoolId !== null) {
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(schoolId: $schoolId, operation: fn () => $runner($schoolId));
        } else {
            $runner(null);
        }

        return $swept;
    }
}
