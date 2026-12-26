<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Domain\Content\Enums\VidAssetType;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;

final readonly class AssembleModule
{
    public function __construct(
        private AgentRunnerGateway|false|null $agentRunner = null,
        private AgentTaskReader|false|null $tasks = null,
        private ContentAssemblyFromAiOutput|false|null $assemblyOutput = null,
        private FireContentModuleEdge|false|null $edges = null,
    ) {}

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function execute(string $moduleId, string $schoolId, array $scopeIds, ?string $actorId = null): ?string
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.assemblemodule.execute', 'content');
        $outcome = RuntimeOwnerAdmission::resolveCollaborator($this->agentRunner, AgentRunnerGateway::class)->dispatchVidJob(
            jobType: VidJobType::Assembly,
            moduleId: $moduleId,
            sceneId: null,
            schoolId: $schoolId,
            request: new GenerationRequest(
                moduleId: $moduleId,
                sceneId: null,
                promptPayload: ['assemble' => true, 'module_id' => $moduleId],
            ),
            scopeIds: $scopeIds,
            actorId: $actorId,
        );

        if (! $outcome->accepted() || $outcome->job === null) {
            return null;
        }

        $jobRef = $outcome->job;
        $taskId = $jobRef->aiTaskId;

        if (! RuntimeOwnerAdmission::resolveCollaborator($this->tasks, AgentTaskReader::class)->isAttested(taskId: $taskId)) {
            VidGenerationJob::query()->whereKey($jobRef->jobId)->update([
                'status' => VidJobStatus::Failed->value,
                'error' => 'Прогон сборки не завершён.',
            ]);

            return null;
        }

        $output = RuntimeOwnerAdmission::resolveCollaborator($this->tasks, AgentTaskReader::class)->output(taskId: $taskId);
        if ($output === null) {
            VidGenerationJob::query()->whereKey($jobRef->jobId)->update([
                'status' => VidJobStatus::Failed->value,
                'error' => 'Сборка не вернула output.',
            ]);

            return null;
        }

        try {
            $storageRef = RuntimeOwnerAdmission::resolveCollaborator($this->assemblyOutput, ContentAssemblyFromAiOutput::class)->storageRef(output: $output);
        } catch (LogicException $exception) {
            VidGenerationJob::query()->whereKey($jobRef->jobId)->update([
                'status' => VidJobStatus::Failed->value,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        $diskName = config('filesystems.default');
        if (! is_string($diskName)) {
            VidGenerationJob::query()->whereKey($jobRef->jobId)->update([
                'status' => VidJobStatus::Failed->value,
                'error' => 'Конфигурация хранилища недоступна.',
            ]);

            return null;
        }

        $disk = Storage::disk($diskName);
        if (! $disk->exists($storageRef)) {
            VidGenerationJob::query()->whereKey($jobRef->jobId)->update([
                'status' => VidJobStatus::Failed->value,
                'error' => 'Артефакт сборки отсутствует в хранилище.',
            ]);

            return null;
        }

        DB::transaction(function () use ($moduleId, $storageRef, $jobRef): void {
            $asset = VidAsset::query()->create([
                'module_id' => $moduleId,
                'asset_type' => VidAssetType::VideoClip->value,
                'storage_ref' => $storageRef,
                'generation_job_id' => $jobRef->jobId,
            ]);
            VidGenerationJob::query()->whereKey($jobRef->jobId)->update([
                'status' => VidJobStatus::Succeeded->value,
                'output_asset_id' => $asset->id,
            ]);
        });

        return RuntimeOwnerAdmission::resolveCollaborator($this->edges, FireContentModuleEdge::class)->execute(edge: 'module.assemble', moduleId: $moduleId, actorId: $actorId);
    }
}
