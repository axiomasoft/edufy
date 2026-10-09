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

        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.contentmoduleguards.canScript');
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

        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.contentmoduleguards.canStoryboard');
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

        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.contentmoduleguards.canGenerate');
        $sceneIds = VidScene::query()
            ->whereIn('storyboard_id', VidStoryboard::query()->where('module_id', $moduleId)->pluck('id'))
            ->pluck('id');

        if ($sceneIds->isEmpty()) {
            return false;
        }

        foreach ($sceneIds as $sceneId) {
            if (! is_string($sceneId)) {
                return false;
            }
            if (! $this->hasActiveOrSucceededJob(moduleId: $moduleId, sceneId: $sceneId, jobType: VidJobType::VideoGen)) {
                return false;
            }
            if (! $this->hasActiveOrSucceededJob(moduleId: $moduleId, sceneId: $sceneId, jobType: VidJobType::Tts)) {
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

        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.contentmoduleguards.canSubmitQa');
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

    private function hasActiveOrSucceededJob(string $moduleId, string $sceneId, VidJobType $jobType): bool
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.contentmoduleguards.hasActiveOrSucceededJob');
        return VidGenerationJob::query()
            ->where('module_id', $moduleId)
            ->where('scene_id', $sceneId)
            ->where('job_type', $jobType)
            ->whereIn('status', [VidJobStatus::Queued, VidJobStatus::Running, VidJobStatus::Succeeded])
            ->exists();
    }

    private function hasSucceededModuleJob(string $moduleId, VidJobType $jobType): bool
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.contentmoduleguards.hasSucceededModuleJob');
        return VidGenerationJob::query()
            ->where('module_id', $moduleId)
            ->whereNull('scene_id')
            ->where('job_type', $jobType)
            ->where('status', VidJobStatus::Succeeded)
            ->exists();
    }
}
