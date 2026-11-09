<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Library;

use ContentStudio\Application\Content\Publication\ModuleReadAuthority;
use ContentStudio\Application\Ports\Ai\LibrarySegment;
use ContentStudio\Application\Ports\Ai\LibrarySegmentPort;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\VidAssetType;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class ResolveLibrarySegment implements LibrarySegmentPort
{
    public function resolveForTopic(string $topicId): ?LibrarySegment
    {
        OwnerAdmission::require('content.application.content.library.resolvelibrarysegment.resolveForTopic');
        OwnerAdmission::require('content.infrastructure.content.publishedmoduleeloquentreader.isPublished');
        $assets = VidAsset::query()
            ->select('vid_assets.*', 'cnt_module_publications.accepted_id as publication_receipt')
            ->join('cnt_modules', 'cnt_modules.id', '=', 'vid_assets.module_id')
            ->join('cnt_module_publications', 'cnt_module_publications.module_id', '=', 'cnt_modules.id')
            ->join('cnt_courses', 'cnt_courses.id', '=', 'cnt_modules.course_id')
            ->join('kb_entries', 'kb_entries.id', '=', 'cnt_courses.kb_entry_id')
            ->where('kb_entries.topic_id', $topicId)
            ->where('cnt_module_publications.school_id', app(TenantContext::class)->key()->storedId())
            ->where('cnt_modules.status', ContentModuleStatus::Published->value)
            ->where('vid_assets.asset_type', VidAssetType::VideoClip->value)
            ->orderBy('cnt_modules.sequence')
            ->orderBy('vid_assets.id')
            ->get();

        $asset = $assets->first(fn (VidAsset $candidate): bool => app(ModuleReadAuthority::class)->allows($candidate->module_id, $candidate->publication_receipt));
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
