<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use AiCore\Contracts\AgentTaskReader;
use ContentStudio\Contracts\GenerationRequest;
use ContentStudio\Domain\Content\Enums\VidAssetType;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;

final readonly class AssembleModule
{
    public function __construct(
        private AgentRunnerGateway $agentRunner,
        private AgentTaskReader $tasks,
        private ContentAssemblyFromAiOutput $assemblyOutput,
        private FireContentModuleEdge $edges,
    ) {}

    /**
     * @param  array<string, string>  $scopeIds
     */
    public function execute(string $moduleId, string $schoolId, array $scopeIds, ?string $actorId = null): ?string
    {
        $outcome = $this->agentRunner->dispatchVidJob(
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

        if (! $this->tasks->isAttested(taskId: $taskId)) {
            VidGenerationJob::query()->whereKey($jobRef->jobId)->update([
                'status' => VidJobStatus::Failed->value,
                'error' => 'Прогон сборки не завершён.',
            ]);

            return null;
        }

        $output = $this->tasks->output(taskId: $taskId);
        if ($output === null) {
            VidGenerationJob::query()->whereKey($jobRef->jobId)->update([
                'status' => VidJobStatus::Failed->value,
                'error' => 'Сборка не вернула output.',
            ]);

            return null;
        }

        try {
            $storageRef = $this->assemblyOutput->storageRef(output: $output);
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

        return $this->edges->execute(edge: 'module.assemble', moduleId: $moduleId, actorId: $actorId);
    }
}
