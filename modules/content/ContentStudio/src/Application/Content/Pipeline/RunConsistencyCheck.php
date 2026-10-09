<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use AiCore\Contracts\AgentTaskReader;
use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use LogicException;

final readonly class RunConsistencyCheck
{
    public function __construct(
        private AgentRunnerGateway|false|null $agentRunner = null,
        private AgentTaskReader|false|null $tasks = null,
        private ContentConsistencyFromAiOutput|false|null $consistencyOutput = null,
        private FireContentModuleEdge|false|null $edges = null,
    ) {}

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function execute(string $moduleId, string $schoolId, array $scopeIds, ?string $actorId = null): ?string
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.runconsistencycheck.execute');
        $outcome = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->agentRunner, \ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway::class)->dispatchVidJob(
            jobType: VidJobType::ConsistencyCheck,
            moduleId: $moduleId,
            sceneId: null,
            schoolId: $schoolId,
            request: new GenerationRequest(
                moduleId: $moduleId,
                sceneId: null,
                promptPayload: ['check' => true, 'module_id' => $moduleId],
            ),
            scopeIds: $scopeIds,
            actorId: $actorId,
        );

        if (! $outcome->accepted() || $outcome->job === null) {
            return null;
        }

        $jobRef = $outcome->job;
        $taskId = $jobRef->aiTaskId;

        if (! \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->tasks, \AiCore\Contracts\AgentTaskReader::class)->isAttested(taskId: $taskId)) {
            VidGenerationJob::query()->whereKey($jobRef->jobId)->update([
                'status' => VidJobStatus::Failed->value,
                'error' => 'Прогон проверки консистентности не завершён.',
            ]);

            return null;
        }

        $output = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->tasks, \AiCore\Contracts\AgentTaskReader::class)->output(taskId: $taskId);
        if ($output === null) {
            VidGenerationJob::query()->whereKey($jobRef->jobId)->update([
                'status' => VidJobStatus::Failed->value,
                'error' => 'Проверка консистентности не вернула output.',
            ]);

            return null;
        }

        try {
            $passed = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->consistencyOutput, \ContentStudio\Application\Content\Pipeline\ContentConsistencyFromAiOutput::class)->passed(output: $output);
        } catch (LogicException $exception) {
            VidGenerationJob::query()->whereKey($jobRef->jobId)->update([
                'status' => VidJobStatus::Failed->value,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if (! $passed) {
            VidGenerationJob::query()->whereKey($jobRef->jobId)->update([
                'status' => VidJobStatus::Failed->value,
                'error' => 'Проверка консистентности не пройдена.',
            ]);

            return null;
        }

        VidGenerationJob::query()->whereKey($jobRef->jobId)->update(['status' => VidJobStatus::Succeeded->value]);

        return \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->edges, \ContentStudio\Application\Content\Pipeline\FireContentModuleEdge::class)->execute(edge: 'module.consistency_pass', moduleId: $moduleId, actorId: $actorId);
    }
}
