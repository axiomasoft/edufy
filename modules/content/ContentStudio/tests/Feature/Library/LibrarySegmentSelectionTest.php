<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use ContentStudio\Application\Content\Classification\CourseAgeRating;
use ContentStudio\Application\Content\Library\ResolveLibrarySegment;
use ContentStudio\Application\Content\Publication\ArchiveModule;
use ContentStudio\Application\Content\Publication\ModuleMaterialQa;
use ContentStudio\Application\Content\Publication\ModuleReadAuthority;
use ContentStudio\Application\Content\Publication\PrepareModulePublication;
use ContentStudio\Application\Content\Publication\PublishModule;
use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Application\Ports\Ai\ProductionProvenance;
use ContentStudio\Application\Ports\Commerce\EntitlementPort;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Infrastructure\Content\PublishedModuleEloquentReader;
use ContentStudio\Tests\Support\KbPrescreenFixture;
use ContentStudio\Tests\Support\ModulePublicationForeignFixture;
use ContentStudio\Tests\Support\ModulePublicationOwnerFixture;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__, 2).'/Support/ModulePublicationOwnerFixture.php';

/** Actual owner publisher/LOGIN; named prescreen and AI components, no live provider or user authority. */
#[Group('k1-real')]
final class LibrarySegmentSelectionTest extends ServiceTestCase
{
    use ModulePublicationOwnerFixture;

    private const ACTOR = '01920000-0000-7000-8000-0000000000b1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectModuleQa();
        $this->enableModulePublicationComponent();
        $this->app->instance(PublicationPrescreen::class, new KbPrescreenFixture);
        $foreign = new ModulePublicationForeignFixture;
        foreach ([AgentTaskReader::class, ProductionProvenance::class, EntitlementPort::class] as $port) {
            $this->app->instance($port, $foreign);
        }
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach (['content.application.content.library.resolvelibrarysegment.resolveForTopic',
            'content.application.content.classification.courseagerating.of',
            'content.infrastructure.content.publishedmoduleeloquentreader.isPublished'] as $id) {
            $catalog['capabilities'][$id]['available'] = true;
        }
        file_put_contents(ServiceCatalog::path('capabilities.json'), json_encode($catalog, JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        $this->restoreModulePublicationComponent();
        $this->restoreModuleQa();
        parent::tearDown();
    }

    public function test_selects_accepted_published_clip_by_sequence_and_retains_age_draft_and_legacy_denials(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $first = $this->moduleQaMaterial(self::ACTOR);
            $second = $this->moduleQaMaterial(self::ACTOR);
            $draft = $this->moduleQaMaterial(self::ACTOR);
            $first->update(['sequence' => 2]);
            $second->update(['course_id' => $first->course_id, 'sequence' => 1, 'age_rating' => '16+']);
            $draft->update(['course_id' => $first->course_id, 'sequence' => 0, 'age_rating' => '18+']);
            $clips = [];
            foreach ([2 => $first, 1 => $second] as $sequence => $module) {
                app(ModuleMaterialQa::class)->record($module->id, self::ACTOR, QaReviewVerdict::Approved, true);
                app(PrepareModulePublication::class)->execute($module->id);
                app(ModuleMaterialQa::class)->record($module->id, self::ACTOR, QaReviewVerdict::Approved, true);
                app(PublishModule::class)->execute($module->id, self::ACTOR);
                $clips[$sequence] = VidAsset::query()->where('module_id', $module->id)->sole();
            }
            $legacy = CntModule::factory()->create(['course_id' => $first->course_id, 'sequence' => -1,
                'age_rating' => '18+', 'age_rating_basis' => 'Unbound historical quarantine', 'production_manifest' => ['schema_version' => 1]]);
            DB::getPdo()->prepare("UPDATE cnt_modules SET status = 'published' WHERE id = ?")->execute([$legacy->id]);
            $topic = $first->course->kbEntry->topic_id;
            $segment = app(ResolveLibrarySegment::class)->resolveForTopic($topic);
            self::assertSame($clips[1]->id, $segment?->assetId);
            self::assertNotSame($clips[2]->id, $segment?->assetId);
            self::assertSame($second->id, $segment?->moduleId);
            self::assertSame($topic, $segment?->topicId);
            self::assertSame($clips[1]->storage_ref, $segment?->storageRef);
            self::assertSame(AgeRating::SixteenPlus, app(CourseAgeRating::class)->of($first->course_id));
            self::assertFalse(app(PublishedModuleEloquentReader::class)->isPublished($legacy->id));

            $authority = app(ModuleReadAuthority::class);
            self::assertSame([true, true, false, false], $authority->allowsMany([
                ['module_id' => $first->id, 'accepted_id' => null],
                ['module_id' => $second->id, 'accepted_id' => null],
                ['module_id' => $legacy->id, 'accepted_id' => null],
                ['module_id' => $first->id, 'accepted_id' => (string) Str::uuid7()],
            ]));
            $batchReads = 0;
            DB::listen(static function ($query) use (&$batchReads): void {
                if (str_starts_with($query->sql, 'SELECT requested.position, cnt_module_publication_current')) {
                    $batchReads++;
                }
            });
            self::assertSame(array_fill(0, 501, true), $authority->allowsMany(array_fill(0, 501, ['module_id' => $first->id, 'accepted_id' => null])));
            self::assertSame(2, $batchReads);

            app(ArchiveModule::class)->execute($second->id, self::ACTOR);
            self::assertSame($clips[2]->id, app(ResolveLibrarySegment::class)->resolveForTopic($topic)?->assetId);
            self::assertSame(AgeRating::SixPlus, app(CourseAgeRating::class)->of($first->course_id));
        });
    }
}
