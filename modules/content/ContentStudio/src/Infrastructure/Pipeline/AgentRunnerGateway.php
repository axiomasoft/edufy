<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Pipeline;

use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Domain\Enums\AgentCode;
use ContentStudio\Application\Content\Pipeline\ResolveStyleProfile;
use ContentStudio\Application\Content\Providers\DispatchVidGenerationJob;
use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Contracts\ProviderDispatchDenyReason;
use ContentStudio\Contracts\ProviderDispatchOutcome;
use ContentStudio\Contracts\ProviderGateDecision;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use LogicException;

final readonly class AgentRunnerGateway
{
    public function __construct(
        private AgentRunner|false|null $runner = null,
        private ResolveStyleProfile|false|null $styleProfiles = null,
        private DispatchVidGenerationJob|false|null $dispatchJob = null,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function runAgent(
        AgentCode $agentCode,
        string $schoolId,
        string $subjectType,
        string $subjectId,
        array $input,
        ?string $actorId,
    ): string {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.infrastructure.pipeline.agentrunnergateway.runAgent');
        if (\ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->styleProfiles, \ContentStudio\Application\Content\Pipeline\ResolveStyleProfile::class)->forModule(moduleId: $this->moduleIdFromSubject(subjectType: $subjectType, subjectId: $subjectId)) === null) {
            throw new LogicException('Style profile недоступен для модуля.');
        }

        $handle = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->runner, \AiCore\Contracts\AgentRunner::class)->run(request: new AgentRunRequest(
            agentCode: $agentCode->value,
            schoolId: $schoolId,
            input: $input,
            subjectType: $subjectType,
            subjectId: $subjectId,
            initiatedBy: $actorId,
        ));

        return $handle->taskId;
    }

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function authorizeVidJob(VidJobType $jobType, string $moduleId, array $scopeIds): ProviderGateDecision
    {
        if (\ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->styleProfiles, \ContentStudio\Application\Content\Pipeline\ResolveStyleProfile::class)->forModule(moduleId: $moduleId) === null) {
            throw new LogicException('Style profile недоступен для модуля.');
        }

        return \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->dispatchJob, \ContentStudio\Application\Content\Providers\DispatchVidGenerationJob::class)->authorize(jobType: $jobType, scopeIds: $scopeIds);
    }

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function dispatchVidJob(
        VidJobType $jobType,
        string $moduleId,
        ?string $sceneId,
        string $schoolId,
        GenerationRequest $request,
        array $scopeIds,
        ?string $actorId,
        int $attempt = 1,
    ): ProviderDispatchOutcome {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.infrastructure.pipeline.agentrunnergateway.dispatchVidJob');
        $gate = $this->authorizeVidJob(jobType: $jobType, moduleId: $moduleId, scopeIds: $scopeIds);
        if (! $gate->allowed) {
            return ProviderDispatchOutcome::denied(
                reason: $gate->denyReason ?? ProviderDispatchDenyReason::ProviderNotConfigured,
                message: $gate->message ?? 'Провайдер недоступен.',
            );
        }

        $subjectType = $sceneId === null ? 'cnt_modules' : 'vid_scenes';
        $subjectId = $sceneId ?? $moduleId;
        $agentCode = match ($jobType) {
            VidJobType::VideoGen => AgentCode::ContentVideoGen,
            VidJobType::Tts => AgentCode::ContentTtsGen,
            VidJobType::ConsistencyCheck => AgentCode::ContentConsistencyCheck,
            VidJobType::Assembly => AgentCode::ContentAssembly,
        };

        $taskId = $this->runAgent(
            agentCode: $agentCode,
            schoolId: $schoolId,
            subjectType: $subjectType,
            subjectId: $subjectId,
            input: ['prompt' => json_encode($request->promptPayload, JSON_THROW_ON_ERROR)],
            actorId: $actorId,
        );

        $outcome = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->dispatchJob, \ContentStudio\Application\Content\Providers\DispatchVidGenerationJob::class)->execute(
            jobType: $jobType,
            moduleId: $moduleId,
            sceneId: $sceneId,
            aiTaskId: $taskId,
            request: $request,
            scopeIds: $scopeIds,
            attempt: $attempt,
        );

        if (! $outcome->accepted()) {
            return ProviderDispatchOutcome::failed(
                message: $outcome->message ?? 'Джоба не поставлена после завершения агента.',
            );
        }

        return $outcome;
    }

    private function moduleIdFromSubject(string $subjectType, string $subjectId): string
    {
        if ($subjectType === 'cnt_modules') {
            return $subjectId;
        }

        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.infrastructure.pipeline.agentrunnergateway.moduleIdFromSubject');
        $scene = VidScene::query()
            ->with('storyboard')
            ->whereKey($subjectId)
            ->first();
        if (! $scene instanceof VidScene) {
            return $subjectId;
        }

        $storyboard = $scene->storyboard;
        if (! $storyboard instanceof VidStoryboard) {
            return $subjectId;
        }

        return $storyboard->module_id;
    }
}
