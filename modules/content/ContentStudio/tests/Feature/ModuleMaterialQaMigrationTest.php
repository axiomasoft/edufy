<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use ContentStudio\Domain\Content\Models\CntModuleMaterialBasis;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Tests\Support\ModuleQaOwnerFixture;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/../Support/ModuleQaOwnerFixture.php';

/** Administrator DDL contour; the runtime class separately proves the actual QA guard. */
#[Group('k1-real')]
final class ModuleMaterialQaMigrationTest extends ServiceTestCase
{
    use ModuleQaOwnerFixture;

    private const string ACTOR = '01920000-0000-7000-8000-0000000000b1';

    public function test_empty_rollback_reinstall_and_no_fabricated_legacy_binding(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $this->connectModuleQa();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $legacy = CntQaReview::factory()->create(['module_id' => $module->id, 'reviewed_by' => self::ACTOR]);
            $this->restoreModuleQa();
            $publication = require dirname(__DIR__, 2).'/database/migrations/2026_10_17_070000_create_module_publication_custody.php';
            $withdrawal = require dirname(__DIR__, 2).'/database/migrations/2026_10_17_080000_create_module_revision_withdrawals.php';
            $withdrawal->down();
            $publication->down();
            $this->migration()->down();
            self::assertFalse(Schema::hasTable('cnt_module_material_bases'));
            self::assertFalse(Schema::hasColumn('cnt_modules', 'material_revision'));
            $this->migration()->up();
            $publication->up();
            $withdrawal->up();
            self::assertTrue(Schema::hasTable('cnt_module_material_bases'));
            self::assertNull($legacy->fresh()->material_basis_id);
            self::assertSame(0, CntModuleMaterialBasis::query()->count());
        });
    }

    public static function usedCustody(): array
    {
        return ['material only' => [false], 'reviewed' => [true]];
    }

    #[DataProvider('usedCustody')]
    public function test_material_and_review_custody_survive_reassignment_deletion_and_rollback(bool $reviewed): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($reviewed): void {
            $this->connectModuleQa();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $basis = CntModuleMaterialBasis::query()->create(['module_id' => $module->id, 'material_revision' => $module->material_revision,
                'content_hash' => str_repeat('f', 64), 'policy_hash' => str_repeat('e', 64), 'material' => ['invented' => true], 'policy' => ['invented' => true], 'school_id' => null])->refresh();
            self::assertNotSame(str_repeat('f', 64), $basis->content_hash);
            self::assertNotSame(str_repeat('e', 64), $basis->policy_hash);
            self::assertNull($basis->school_id);
            self::assertArrayHasKey('scripts', $basis->material);
            $review = $reviewed ? CntQaReview::factory()->create(['module_id' => $module->id, 'material_basis_id' => $basis->id, 'reviewed_by' => self::ACTOR]) : null;
            $this->restoreModuleQa();
            $attempts = [fn () => DB::getPdo()->prepare('UPDATE cnt_module_material_bases SET school_id = ? WHERE id = ?')->execute([(string) Str::uuid7(), $basis->id]),
                fn () => $basis->update(['module_id' => (string) Str::uuid7()]),
                fn () => $basis->update(['content_hash' => str_repeat('a', 64)]),
                fn () => $basis->delete(), fn () => $module->delete(), fn () => $this->migration()->down()];
            if ($review !== null) {
                $attempts[] = fn () => $review->update(['verdict' => 'rejected']);
                $attempts[] = fn () => $review->update(['module_id' => (string) Str::uuid7()]);
                $attempts[] = fn () => $review->delete();
            }
            foreach ($attempts as $attempt) {
                try {
                    DB::transaction($attempt);
                    self::fail('Used custody must survive.');
                } catch (\PDOException $error) {
                    self::assertSame('23514', $error->getCode());
                }
            }
            self::assertTrue(Schema::hasTable('cnt_module_material_bases'));
            self::assertSame(1, CntModuleMaterialBasis::query()->count());
            self::assertSame($reviewed ? 1 : 0, CntQaReview::query()->count());
        });
    }

    public function test_preexisting_published_material_remains_immutable_without_inventing_a_qa_approval(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $this->connectModuleQa();
            $module = $this->moduleQaMaterial(self::ACTOR);
            // Historical published-row fixture only; never a successful PublishModule or moderation acceptance.
            DB::getPdo()->prepare("UPDATE cnt_modules SET status = 'published', production_manifest = ? WHERE id = ?")->execute(['{"schema_version":1,"historical_fixture":true}', $module->id]);
            self::assertSame(0, CntQaReview::query()->count());
            self::assertSame(0, CntModuleMaterialBasis::query()->count());
            $this->restoreModuleQa();
            foreach (["UPDATE cnt_modules SET title = 'rewrite'", "UPDATE cnt_modules SET production_manifest = '{}'",
                "UPDATE cnt_scripts SET visual_stream = 'rewrite'", "UPDATE vid_storyboards SET status = 'draft'",
                "UPDATE vid_scenes SET description = 'rewrite'", "UPDATE vid_assets SET storage_ref = 'rewrite'",
                "UPDATE vid_generation_jobs SET provider_adapter = 'rewrite'", "UPDATE cnt_courses SET title = 'rewrite'",
                "UPDATE cnt_style_profiles SET tone = 'rewrite'", 'UPDATE cnt_templates SET is_active = false',
                'DELETE FROM vid_scenes', 'DELETE FROM cnt_modules'] as $sql) {
                try {
                    DB::transaction(fn () => DB::getPdo()->exec($sql));
                    self::fail('Existing published material must remain immutable.');
                } catch (\PDOException $error) {
                    self::assertSame('23514', $error->getCode());
                }
            }
            self::assertNotSame('rewrite', $module->fresh()->title);
            self::assertSame(['schema_version' => 1, 'historical_fixture' => true], $module->fresh()->production_manifest);
        });
    }

    private function migration(): object
    {
        return require dirname(__DIR__, 2).'/database/migrations/2026_10_17_060000_create_module_material_qa_basis.php';
    }
}
