<?php

declare(strict_types=1);

use ContentStudio\Application\Content\Library\ResolveLibrarySegment;
use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\VidAssetType;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;

// C4.2 U7b prerequisite: migrate the former AI test's producer selection assertion to its actual owning service.
// Published rows are input facts for this read-only case; publication/entitlement/provider acceptance stays C4.3.
it('selects the published clip deterministically by module sequence on the Content owner', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $entry = KbEntry::factory()->create();
        $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id]);
        $assets = [];
        foreach ([2, 1] as $sequence) {
            $module = CntModule::factory()->create([
                'course_id' => $course->id,
                'sequence' => $sequence,
                'status' => ContentModuleStatus::Decomposed->value,
                'age_rating' => AgeRating::cases()[0]->value,
                'age_rating_basis' => 'native selection input fact',
                'production_manifest' => ['schema_version' => 1],
            ]);
            $job = VidGenerationJob::factory()->create(['module_id' => $module->id]);
            $assets[$sequence] = VidAsset::factory()->create([
                'module_id' => $module->id,
                'generation_job_id' => $job->id,
                'asset_type' => VidAssetType::VideoClip->value,
            ]);
            // Historical read fixture: finish its material before freezing it, with no fabricated QA approval.
            DB::getPdo()->prepare('UPDATE cnt_modules SET status = ? WHERE id = ?')->execute([ContentModuleStatus::Published->value, $module->id]);
        }
        $segment = app(ResolveLibrarySegment::class)->resolveForTopic($entry->topic_id);
        expect($segment?->assetId)->toBe($assets[1]->id)
            ->and($segment?->assetId)->not->toBe($assets[2]->id)
            ->and($segment?->moduleId)->toBe($assets[1]->module_id)
            ->and($segment?->topicId)->toBe($entry->topic_id)
            ->and($segment?->storageRef)->toBe($assets[1]->storage_ref);
    });
});
