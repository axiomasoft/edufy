<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Library;

use AiCore\Contracts\LibrarySegment;
use AiCore\Contracts\LibrarySegmentPort;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\VidAssetType;
use ContentStudio\Domain\Content\Models\VidAsset;

final readonly class ResolveLibrarySegment implements LibrarySegmentPort
{
    public function resolveForTopic(string $topicId): ?LibrarySegment
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.library.resolvelibrarysegment.resolveForTopic');
        $asset = VidAsset::query()
            ->select('vid_assets.*')
            ->join('cnt_modules', 'cnt_modules.id', '=', 'vid_assets.module_id')
            ->join('cnt_courses', 'cnt_courses.id', '=', 'cnt_modules.course_id')
            ->join('kb_entries', 'kb_entries.id', '=', 'cnt_courses.kb_entry_id')
            ->where('kb_entries.topic_id', $topicId)
            ->where('cnt_modules.status', ContentModuleStatus::Published->value)
            ->where('vid_assets.asset_type', VidAssetType::VideoClip->value)
            ->orderBy('cnt_modules.sequence')
            ->orderBy('vid_assets.id')
            ->first();

        if (! $asset instanceof VidAsset) {
            return null;
        }

        return new LibrarySegment(
            assetId: $asset->id,
            moduleId: $asset->module_id,
            topicId: $topicId,
            storageRef: $asset->storage_ref,
            durationSeconds: $asset->duration_seconds,
        );
    }
}
