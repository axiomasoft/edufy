<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use ContentStudio\Application\Content\Classification\ClassifyModuleAge;
use ContentStudio\Application\Content\Publication\ModuleMaterialQa;
use ContentStudio\Application\Content\Publication\ModulePublicationContext;
use ContentStudio\Application\Content\Publication\PublicationGuards;
use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Contracts\LegalPublicationVerdict;
use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntModuleMaterialBasis;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use ContentStudio\Tests\Support\ModuleQaAuditRow;
use ContentStudio\Tests\Support\ModuleQaOwnerFixture;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/../Support/ModuleQaOwnerFixture.php';

#[Group('k1-real')]
final class ModuleMaterialQaTest extends ServiceTestCase
{
    use ModuleQaOwnerFixture;

    private const string ACTOR = '01920000-0000-7000-8000-0000000000b1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectModuleQa();
    }

    protected function tearDown(): void
    {
        $this->restoreModuleQa();
        parent::tearDown();
    }

    public function test_production_guard_writer_and_helper_deny_without_sql_or_effects(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $module = $this->moduleQaMaterial(self::ACTOR);
            $queries = [];
            DB::listen(function ($query) use (&$queries): void {
                $queries[] = $query->sql;
            });
            foreach ([fn () => app(ModuleMaterialQa::class)->record($module->id, self::ACTOR, QaReviewVerdict::Approved, true),
                fn () => app(ModuleMaterialQa::class)->currentApproved($module->id),
                fn () => app(PublicationGuards::class)->canPublish($module->toArray(), [])] as $attempt) {
                try {
                    $attempt();
                    self::fail('Production must remain closed.');
                } catch (CapabilityUnavailable $error) {
                    self::assertSame('content', $error->owner);
                    $expected = ServiceCatalog::read('capabilities.json')['capabilities'][$error->operation];
                    self::assertSame($expected['reason'], $error->reason);
                    self::assertContains($error->operation, [
                        'content.application.content.publication.publicationguards.hasApprovedQaReview',
                        'content.application.content.publication.publicationguards.canPublish',
                    ]);
                }
            }
            self::assertSame([], $queries);
            self::assertSame(0, CntModuleMaterialBasis::query()->count());
            self::assertSame(0, CntQaReview::query()->count());
            self::assertSame(0, DB::table('carrier_outbox')->count());
        });
    }

    public function test_exact_current_qa_guard_and_database_derived_hashes_then_edit_and_aba(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $production = ServiceCatalog::read('capabilities.json');
            $this->moduleQaComponent();
            self::assertSame(array_diff_key($production['capabilities'], array_flip(self::QA_CAPABILITIES)), array_diff_key(ServiceCatalog::read('capabilities.json')['capabilities'], array_flip(self::QA_CAPABILITIES)));
            $module = $this->moduleQaMaterial(self::ACTOR);
            $review = $this->approve($module);
            self::assertSame('content_runtime', DB::selectOne('SELECT session_user AS login')->login);
            self::assertTrue($this->guard($module));
            $basis = CntModuleMaterialBasis::query()->findOrFail($review->material_basis_id);
            $hashes = DB::selectOne('SELECT encode(sha256(convert_to(?::jsonb::text, ?)), ?) AS material, encode(sha256(convert_to(?::jsonb::text, ?)), ?) AS policy', [json_encode($basis->material), 'UTF8', 'hex', json_encode($basis->policy), 'UTF8', 'hex']);
            self::assertSame($hashes->material, $basis->content_hash);
            self::assertSame($hashes->policy, $basis->policy_hash);
            $original = $module->title;
            $module->update(['title' => 'Revision two']);
            self::assertFalse($this->guard($module));
            $module->update(['title' => $original]);
            self::assertSame($basis->material_revision + 2, $module->fresh()->material_revision);
            self::assertFalse($this->guard($module));
            $newReview = $this->approve($module);
            self::assertNotSame($review->material_basis_id, $newReview->material_basis_id);
            self::assertTrue($this->guard($module));
            self::assertSame(2, CntModuleMaterialBasis::query()->count());
            self::assertSame($basis->material, $basis->fresh()->material);
            $this->restoreModuleQa();
            self::assertSame($production, ServiceCatalog::read('capabilities.json'));
            $this->expectException(CapabilityUnavailable::class);
            app(ModuleMaterialQa::class)->currentApproved($module->id);
        });
    }

    public static function changedOwnerRows(): array
    {
        return [
            'script' => ['cnt_scripts', 'visual_stream', 'edited visual stream'],
            'storyboard' => ['vid_storyboards', 'approved_by', '01920000-0000-7000-8000-0000000000b2'],
            'scene' => ['vid_scenes', 'description', 'edited scene'],
            'clip' => ['vid_assets', 'storage_ref', 'different/clip.mp4'],
            'job' => ['vid_generation_jobs', 'provider_adapter', 'changed-adapter'],
            'course' => ['cnt_courses', 'title', 'changed course'],
            'KB material' => ['kb_entries', 'age_max', 17],
            'source legal policy' => ['kb_sources', 'legal_review_notes', 'new legal evidence'],
            'style' => ['cnt_style_profiles', 'tone', 'new tone'],
            'template policy' => ['cnt_templates', 'is_active', false],
            'stored manifest' => ['cnt_modules', 'production_manifest', '{"schema_version":1}'],
        ];
    }

    #[DataProvider('changedOwnerRows')]
    public function test_each_owning_write_invalidates_current_qa_and_does_not_mutate_custody(string $table, string $column, mixed $value): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($table, $column, $value): void {
            $this->moduleQaComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $review = $this->approve($module);
            $basis = CntModuleMaterialBasis::query()->findOrFail($review->material_basis_id);
            if (in_array($table, ['kb_sources', 'cnt_modules'], true)) {
                // Deliberate SQL-level edit probe for fields the application reserves to named FSM edges.
                DB::getPdo()->prepare('UPDATE "'.$table.'" SET "'.$column.'" = ?')->execute([$value]);
            } else {
                DB::table($table)->update([$column => $value]);
            }
            self::assertGreaterThan($basis->material_revision, $module->fresh()->material_revision);
            self::assertFalse($this->guard($module));
            self::assertSame($basis->material, $basis->fresh()->material);
            self::assertSame($basis->policy, $basis->fresh()->policy);
        });
    }

    public function test_actual_age_writer_policy_change_invalidates_qa_and_audits_atomically(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $this->moduleQaComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $this->approve($module);
            app(ClassifyModuleAge::class)->execute($module->id, self::ACTOR, AgeRating::TwelvePlus, 'Updated classification evidence');
            self::assertFalse($this->guard($module));
            self::assertSame(1, ModuleQaAuditRow::query()->where('action', 'content.module.age_classified')->count());
            $this->approve($module);
            self::assertTrue($this->guard($module));
        });
    }

    public function test_legacy_approval_never_gets_fabricated_binding_and_latest_reject_wins(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $this->moduleQaComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $legacy = CntQaReview::factory()->create(['module_id' => $module->id, 'reviewed_by' => self::ACTOR]);
            self::assertFalse($this->guard($module));
            $review = $this->approve($module);
            self::assertTrue($this->guard($module));
            app(ModuleMaterialQa::class)->record($module->id, self::ACTOR, QaReviewVerdict::NeedsRework, true);
            self::assertFalse($this->guard($module));
            self::assertNull($legacy->fresh()->material_basis_id);
            $this->deniedSql(fn () => $legacy->update(['material_basis_id' => $review->material_basis_id]));
        });
    }

    public static function nonApproval(): array
    {
        return ['rejected' => ['rejected', true], 'needs rework' => ['needs_rework', true], 'failed consistency' => ['approved', false]];
    }

    #[DataProvider('nonApproval')]
    public function test_nonapproving_or_incomplete_qa_cannot_pass(string $verdict, bool $consistency): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($verdict, $consistency): void {
            $this->moduleQaComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            app(ModuleMaterialQa::class)->record($module->id, self::ACTOR, QaReviewVerdict::from($verdict), $consistency);
            self::assertFalse($this->guard($module));
            self::assertSame('qa', app(ModulePublicationContext::class)->report->blockingGuard);
        });
    }

    public static function incompleteProduction(): array
    {
        return ['queued consistency' => ['consistency_check', 'queued'], 'running consistency' => ['consistency_check', 'running'],
            'failed consistency' => ['consistency_check', 'failed'], 'failed assembly' => ['assembly', 'failed']];
    }

    #[DataProvider('incompleteProduction')]
    public function test_old_success_does_not_hide_latest_failed_or_incomplete_production(string $type, string $status): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($type, $status): void {
            $this->moduleQaComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $this->approve($module);
            VidGenerationJob::factory()->create(['module_id' => $module->id, 'job_type' => $type, 'status' => $status, 'created_at' => now()->addSecond()]);
            $this->approve($module);
            self::assertFalse($this->guard($module));
        });
    }

    public function test_wrong_module_school_and_noncanonical_reviewer_cannot_supply_current_qa(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $this->moduleQaComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $review = $this->approve($module);
            $other = $this->moduleQaMaterial(self::ACTOR);
            self::assertFalse($this->guard($other));
            $this->deniedSql(fn () => CntQaReview::factory()->create(['module_id' => $other->id, 'material_basis_id' => $review->material_basis_id, 'reviewed_by' => self::ACTOR]));
            $this->deniedSql(fn () => app(ModuleMaterialQa::class)->record($module->id, (string) Str::uuid7(), QaReviewVerdict::Approved, true));
            $school = (string) Str::uuid7();
            app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): void {
                $scoped = $this->moduleQaMaterial(self::ACTOR, $school);
                $this->approve($scoped);
                self::assertNotNull(app(ModuleMaterialQa::class)->currentApproved($scoped->id));
                app(TenantContext::class)->runFor(new TenantKey('school', (string) Str::uuid7()), function () use ($scoped): void {
                    try {
                        app(ModuleMaterialQa::class)->currentApproved($scoped->id);
                        self::fail('Wrong school must fail.');
                    } catch (\LogicException $error) {
                        self::assertStringContainsString('exact current owner school', $error->getMessage());
                    }
                });
            });
        });
    }

    public function test_revision_is_generated_and_failed_review_rolls_back_new_basis(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $this->moduleQaComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $revision = $module->material_revision;
            $this->deniedSql(fn () => $module->update(['material_revision' => 9000]));
            $this->deniedSql(fn () => app(ModuleMaterialQa::class)->record($module->id, (string) Str::uuid7(), QaReviewVerdict::Approved, true));
            self::assertSame(0, CntModuleMaterialBasis::query()->count());
            self::assertSame(0, CntQaReview::query()->count());
            self::assertSame($revision, $module->fresh()->material_revision);
            $this->approve($module);
            self::assertTrue($this->guard($module));
        });
    }

    public function test_policy_aba_and_display_version_are_distinct_from_material_revision(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $this->moduleQaComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $review = $this->approve($module);
            $basis = CntModuleMaterialBasis::query()->findOrFail($review->material_basis_id);
            // Display version is owned by the KB publication FSM; this is a SQL-only separation probe.
            DB::getPdo()->exec('UPDATE kb_entries SET version = 42');
            self::assertSame($basis->material_revision, $module->fresh()->material_revision);
            self::assertTrue($this->guard($module));
            DB::table('cnt_templates')->update(['is_active' => false]);
            self::assertFalse($this->guard($module));
            DB::table('cnt_templates')->update(['is_active' => true]);
            self::assertFalse($this->guard($module));
            self::assertSame($basis->material_revision + 2, $module->fresh()->material_revision);
            $new = $this->approve($module);
            self::assertNotSame($basis->id, $new->material_basis_id);
            self::assertSame($basis->policy_hash, CntModuleMaterialBasis::query()->findOrFail($new->material_basis_id)->policy_hash);
            self::assertTrue($this->guard($module));
        });
    }

    public function test_scene_insert_delete_and_reassignment_fence_both_module_revisions(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $this->moduleQaComponent();
            $first = $this->moduleQaMaterial(self::ACTOR);
            $second = $this->moduleQaMaterial(self::ACTOR);
            $this->approve($first);
            $this->approve($second);
            $firstBoard = VidStoryboard::query()->where('module_id', $first->id)->firstOrFail();
            $secondBoard = VidStoryboard::query()->where('module_id', $second->id)->firstOrFail();
            $scene = VidScene::factory()->create(['storyboard_id' => $firstBoard->id, 'sequence' => 99]);
            self::assertFalse($this->guard($first));
            $this->approve($first);
            $scene->update(['storyboard_id' => $secondBoard->id]);
            self::assertFalse($this->guard($first));
            self::assertFalse($this->guard($second));
            $this->approve($second);
            $scene->delete();
            self::assertFalse($this->guard($second));
        });
    }

    public function test_foreign_scene_and_wrong_assembly_custody_cannot_be_approved(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $this->moduleQaComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $other = $this->moduleQaMaterial(self::ACTOR);
            $foreignScene = VidScene::query()->whereIn('storyboard_id', VidStoryboard::query()->where('module_id', $other->id)->select('id'))->firstOrFail();
            $job = VidGenerationJob::factory()->create(['module_id' => $module->id, 'scene_id' => $foreignScene->id]);
            $this->approve($module);
            self::assertFalse($this->guard($module));
            $job->delete();
            $assembly = VidGenerationJob::query()->where('module_id', $module->id)->where('job_type', 'assembly')->firstOrFail();
            $assembly->update(['output_asset_id' => null]);
            $this->approve($module);
            self::assertFalse($this->guard($module));
        });
    }

    public function test_material_edit_waits_for_qa_lock_then_invalidates_the_decision(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $this->moduleQaComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $config = DB::connection()->getConfig();
            $pdo = new \PDO('pgsql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'], $config['username'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('SET search_path TO content');
            $pdo->exec("SET lock_timeout = '100ms'");
            $scene = VidScene::query()->firstOrFail();
            DB::transaction(function () use ($module, $pdo, $scene): void {
                CntModule::query()->whereKey($module->id)->lockForUpdate()->firstOrFail();
                $this->approve($module);
                try {
                    $pdo->prepare('UPDATE vid_scenes SET description = ? WHERE id = ?')->execute(['concurrent edit', $scene->id]);
                    self::fail('The independent material writer must conflict with the QA lock.');
                } catch (\PDOException $error) {
                    self::assertSame('55P03', $error->getCode());
                }
                self::assertTrue($this->guard($module));
            });
            $pdo->prepare('UPDATE vid_scenes SET description = ? WHERE id = ?')->execute(['committed later edit', $scene->id]);
            self::assertFalse($this->guard($module));
        });
    }

    public function test_caller_snapshot_cannot_replace_current_age_policy(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $this->moduleQaComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $module->update(['age_rating' => null, 'age_rating_basis' => null]);
            $this->approve($module);
            $legal = new class implements LegalPublicationGate
            {
                public function isCleared(string $kbEntryId): LegalPublicationVerdict
                {
                    return LegalPublicationVerdict::cleared();
                }
            };
            self::assertFalse((new PublicationGuards(legalGate: $legal))->canPublish([
                'id' => $module->id, 'age_rating' => '6+', 'age_rating_basis' => 'invented caller policy',
            ], []));
            self::assertSame('age', app(ModulePublicationContext::class)->report->blockingGuard);
        });
    }

    private function approve(CntModule $module): CntQaReview
    {
        return app(ModuleMaterialQa::class)->record($module->id, self::ACTOR, QaReviewVerdict::Approved, true);
    }

    private function guard(CntModule $module): bool
    {
        // Legal approval is a named collaborator for this QA prerequisite, never real legal/provider acceptance.
        $legal = new class implements LegalPublicationGate
        {
            public function isCleared(string $kbEntryId): LegalPublicationVerdict
            {
                return LegalPublicationVerdict::cleared();
            }
        };

        return (new PublicationGuards(legalGate: $legal))->canPublish($module->fresh()->toArray(), []);
    }

    private function deniedSql(callable $attempt): void
    {
        try {
            DB::transaction($attempt);
            self::fail('SQL custody or canonical reference must reject this write.');
        } catch (\PDOException $error) {
            self::assertContains($error->getCode(), ['23514', '23503', '42501', 'P0001']);
        }
    }
}
