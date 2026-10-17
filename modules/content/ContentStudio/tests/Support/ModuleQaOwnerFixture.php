<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Support;

use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\CntStyleProfile;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Real owner schema/LOGIN; named material, canonical references and component admissions, never user authority. */
trait ModuleQaOwnerFixture
{
    use CommittedDatabase;

    private ?string $moduleQaBasePath = null;

    private const array QA_CAPABILITIES = [
        'content.application.content.publication.publicationguards.canPublish',
        'content.application.content.publication.publicationguards.hasApprovedQaReview',
        'content.application.content.publication.publicationguards.entitlementAllowsPublication',
        'content.application.content.classification.classifymoduleage.execute',
    ];

    protected function connectModuleQa(): void
    {
        OwnerRuntimeFixture::connect();
    }

    protected function moduleQaComponent(): void
    {
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach (self::QA_CAPABILITIES as $id) {
            $catalog['capabilities'][$id]['available'] = true;
            $catalog['capabilities'][$id]['reason'] = 'Test-only local material/QA prerequisite; no publication or reviewer authority.';
        }
        $temporary = TestResourceGuard::storageRoot().'/module-qa-component-'.Str::uuid7();
        mkdir($temporary.'/bootstrap/catalog', 0700, true);
        foreach (['modules.json', 'data-ownership.json'] as $file) {
            copy(ServiceCatalog::path($file), $temporary.'/bootstrap/catalog/'.$file);
        }
        file_put_contents($temporary.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
        $this->moduleQaBasePath = $this->app->basePath();
        $this->app->setBasePath($temporary);
    }

    protected function restoreModuleQa(): void
    {
        if ($this->moduleQaBasePath !== null) {
            $this->app->setBasePath($this->moduleQaBasePath);
            $this->moduleQaBasePath = null;
        }
        OwnerRuntimeFixture::restore();
    }

    protected function moduleQaMaterial(string $actor, ?string $school = null): CntModule
    {
        $source = KbSource::factory()->create(['created_by' => $actor]);
        $entry = KbEntry::factory()->create(['created_by' => $actor, 'source_id' => $source->id,
            'scope_type' => $school === null ? null : 'org_schools', 'scope_id' => $school]);
        $style = CntStyleProfile::factory()->create(['created_by' => $actor]);
        $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id, 'style_profile_id' => $style->id]);
        $module = CntModule::factory()->create(['course_id' => $course->id, 'status' => 'qa_pending',
            'age_rating' => '6+', 'age_rating_basis' => 'Named component classification', 'age_rated_by' => $actor, 'age_rated_at' => now('UTC')]);
        $script = CntScript::factory()->create(['module_id' => $module->id, 'status' => 'approved', 'approved_by' => $actor]);
        $board = VidStoryboard::factory()->create(['module_id' => $module->id, 'script_id' => $script->id, 'status' => 'approved', 'approved_by' => $actor]);
        VidScene::factory()->create(['storyboard_id' => $board->id]);
        VidGenerationJob::factory()->create(['module_id' => $module->id, 'job_type' => 'consistency_check', 'status' => 'succeeded']);
        $assembly = VidGenerationJob::factory()->create(['module_id' => $module->id, 'job_type' => 'assembly', 'status' => 'succeeded']);
        $clip = VidAsset::factory()->create(['module_id' => $module->id, 'generation_job_id' => $assembly->id, 'storage_ref' => 'component-only/assembled.mp4']);
        $assembly->update(['output_asset_id' => $clip->id]);

        return $module->refresh();
    }
}

/** Scoped read over the actual local audit carrier. */
#[Table(name: 'carrier_audit')]
final class ModuleQaAuditRow extends Model
{
    use BelongsToTenant;

    public function allowsPlatformSchoolRows(): bool
    {
        return false;
    }
}
