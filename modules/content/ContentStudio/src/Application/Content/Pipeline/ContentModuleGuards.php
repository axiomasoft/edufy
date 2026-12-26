<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Application\Content\Publication\PublicationGuards;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Enums\VidJobType;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;

final readonly class ContentModuleGuards
{
    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function canScript(array $snapshot, array $payload): bool
    {
        $moduleId = $this->moduleId($snapshot);
        if ($moduleId === null) {
            return false;
        }

        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.contentmoduleguards.canScript', 'content');

        return CntScript::query()
            ->where('module_id', $moduleId)
            ->where('status', 'approved')
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function canStoryboard(array $snapshot, array $payload): bool
    {
        $moduleId = $this->moduleId($snapshot);
        if ($moduleId === null) {
            return false;
        }

        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.contentmoduleguards.canStoryboard', 'content');
        $storyboard = VidStoryboard::query()
            ->where('module_id', $moduleId)
            ->where('status', 'approved')
            ->first();

        if ($storyboard === null) {
            return false;
        }

        return VidScene::query()->where('storyboard_id', $storyboard->id)->exists();
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function canGenerate(array $snapshot, array $payload): bool
    {
        $moduleId = $this->moduleId($snapshot);
        if ($moduleId === null) {
            return false;
        }

        if (! $this->canStoryboard(snapshot: $snapshot, payload: $payload)) {
            return false;
        }

        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.contentmoduleguards.canGenerate', 'content');
        $sceneIds = VidScene::query()
            ->whereIn('storyboard_id', VidStoryboard::query()->where('module_id', $moduleId)->pluck('id'))
            ->pluck('id');

        if ($sceneIds->isEmpty()) {
            return false;
        }

        $present = null;
        foreach ($sceneIds as $sceneId) {
            if (! is_string($sceneId)) {
                return false;
            }
            $present ??= $this->activeOrSucceededJobPairs(moduleId: $moduleId, sceneIds: $sceneIds->all());
            if (! $this->hasActiveOrSucceededJob(moduleId: $moduleId, sceneId: $sceneId, jobType: VidJobType::VideoGen, present: $present)) {
                return false;
            }
            if (! $this->hasActiveOrSucceededJob(moduleId: $moduleId, sceneId: $sceneId, jobType: VidJobType::Tts, present: $present)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function canConsistencyPass(array $snapshot, array $payload): bool
    {
        $moduleId = $this->moduleId($snapshot);
        if ($moduleId === null) {
            return false;
        }

        return $this->hasSucceededModuleJob(moduleId: $moduleId, jobType: VidJobType::ConsistencyCheck);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function canAssemble(array $snapshot, array $payload): bool
    {
        $moduleId = $this->moduleId($snapshot);
        if ($moduleId === null) {
            return false;
        }

        return $this->hasSucceededModuleJob(moduleId: $moduleId, jobType: VidJobType::Assembly);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function canSubmitQa(array $snapshot, array $payload): bool
    {
        $moduleId = $this->moduleId($snapshot);
        if ($moduleId === null) {
            return false;
        }

        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.contentmoduleguards.canSubmitQa', 'content');

        return DB::table('vid_assets')->where('module_id', $moduleId)->exists();
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function canPublish(array $snapshot, array $payload): bool
    {
        return app(PublicationGuards::class)->canPublish(snapshot: $snapshot, payload: $payload);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function moduleId(array $snapshot): ?string
    {
        $id = $snapshot['id'] ?? null;

        return is_string($id) ? $id : null;
    }

    /**
     * @param  list<mixed>  $sceneIds
     * @return array<string, true>
     */
    private function activeOrSucceededJobPairs(string $moduleId, array $sceneIds): array
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.contentmoduleguards.hasActiveOrSucceededJob', 'content');
        $present = [];
        $jobs = VidGenerationJob::query()
            ->where('module_id', $moduleId)
            ->whereIn('scene_id', array_values(array_filter($sceneIds, is_string(...))))
            ->whereIn('job_type', [VidJobType::VideoGen->value, VidJobType::Tts->value])
            ->whereIn('status', [VidJobStatus::Queued->value, VidJobStatus::Running->value, VidJobStatus::Succeeded->value])
            ->get(['scene_id', 'job_type']);
        foreach ($jobs as $job) {
            $type = $job->job_type instanceof VidJobType ? $job->job_type->value : (string) $job->job_type;
            $present[$moduleId.'|'.$job->scene_id.'|'.$type] = true;
        }

        return $present;
    }

    /** @param  array<string, true>  $present */
    private function hasActiveOrSucceededJob(string $moduleId, string $sceneId, VidJobType $jobType, array $present): bool
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.contentmoduleguards.hasActiveOrSucceededJob', 'content');

        return isset($present[$moduleId.'|'.$sceneId.'|'.$jobType->value]);
    }

    private function hasSucceededModuleJob(string $moduleId, VidJobType $jobType): bool
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.contentmoduleguards.hasSucceededModuleJob', 'content');

        return VidGenerationJob::query()
            ->where('module_id', $moduleId)
            ->whereNull('scene_id')
            ->where('job_type', $jobType)
            ->where('status', VidJobStatus::Succeeded)
            ->exists();
    }
}
