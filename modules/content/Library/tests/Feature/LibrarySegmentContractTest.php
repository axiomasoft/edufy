<?php

declare(strict_types=1);

use AiCore\Contracts\LibrarySegmentPort;
use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\VidAssetType;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;

afterEach(fn () => app(TenantContext::class)->clear());

it('SC-LIBRARY-001 resolves only a published library segment through the public contract', function (): void {
    $topic = KbTopic::factory()->create();
    $author = User::factory()->create();

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($author, $topic): void {
        $entry = KbEntry::factory()->create([
            'topic_id' => $topic->id,
            'created_by' => $author->id,
        ]);
        $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id]);
        $module = CntModule::factory()->create([
            'course_id' => $course->id,
            'sequence' => 1,
            'status' => ContentModuleStatus::QaPending->value,
        ]);
        $job = VidGenerationJob::factory()->create(['module_id' => $module->id]);
        $asset = VidAsset::factory()->create([
            'module_id' => $module->id,
            'generation_job_id' => $job->id,
            'asset_type' => VidAssetType::VideoClip->value,
            'storage_ref' => 'testing://library/segment-1.mp4',
            'duration_seconds' => 180,
        ]);

        $library = app(LibrarySegmentPort::class);

        expect($library->resolveForTopic(topicId: $topic->id))->toBeNull();

        $publishedModule = CntModule::factory()->create([
            'course_id' => $course->id,
            'sequence' => 2,
            'status' => ContentModuleStatus::Published->value,
            'age_rating' => AgeRating::cases()[0]->value,
            'age_rating_basis' => 'SC-LIBRARY-001 fixture',
            'production_manifest' => ['schema_version' => 1],
        ]);
        $publishedAsset = VidAsset::factory()->create([
            'module_id' => $publishedModule->id,
            'generation_job_id' => $job->id,
            'asset_type' => VidAssetType::VideoClip->value,
            'storage_ref' => 'testing://library/published-segment.mp4',
            'duration_seconds' => 180,
        ]);
        $segment = $library->resolveForTopic(topicId: $topic->id);

        expect($segment)->not->toBeNull()
            ->and($segment?->assetId)->toBe($publishedAsset->id)
            ->and($segment?->assetId)->not->toBe($asset->id)
            ->and($segment?->moduleId)->toBe($publishedModule->id)
            ->and($segment?->topicId)->toBe($topic->id)
            ->and($segment?->storageRef)->toBe('testing://library/published-segment.mp4')
            ->and($segment?->durationSeconds)->toBe(180);
    });
});
