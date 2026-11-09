<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature;

use Composer\Autoload\ClassLoader;
use ContentStudio\Application\Content\Classification\ClassifyModuleAge;
use ContentStudio\Application\Content\Classification\ModuleAgeClassificationException;
use ContentStudio\Application\Content\Manifest\BuildProductionManifest;
use ContentStudio\Application\Content\Pipeline\FireContentModuleEdge;
use ContentStudio\Application\Content\Pipeline\ResolveStyleProfile;
use ContentStudio\Application\Content\Pipeline\RetryGenerationJob;
use ContentStudio\Application\Content\Providers\DispatchVidGenerationJob;
use ContentStudio\Application\Content\Publication\ModuleMaterialQa;
use ContentStudio\Application\Content\Publication\ModulePublicationBinding;
use ContentStudio\Application\Content\Publication\ModulePublicationContext;
use ContentStudio\Application\Content\Publication\ModulePublicationScope;
use ContentStudio\Application\Content\Publication\ModuleReadAuthority;
use ContentStudio\Application\Content\Publication\PrepareModulePublication;
use ContentStudio\Application\Content\Publication\PublicationReport;
use ContentStudio\Application\Content\Publication\PublishModule;
use ContentStudio\Application\Ports\Ai\AgentRunHandle;
use ContentStudio\Application\Ports\Ai\AgentRunner;
use ContentStudio\Application\Ports\Ai\AgentRunRequest;
use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use ContentStudio\Application\Ports\Ai\ProductionProvenance;
use ContentStudio\Application\Ports\Commerce\EntitlementPort;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Application\Ports\School\ClassDirectory;
use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Content\Enums\VidJobStatus;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntModuleMaterialBasis;
use ContentStudio\Domain\Content\Models\CntModulePrescreenObservation;
use ContentStudio\Domain\Content\Models\CntModulePrescreenRequest;
use ContentStudio\Domain\Content\Models\CntModulePublicationPreparation;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Infrastructure\Clients\Moderation\HttpPublicationPrescreen;
use ContentStudio\Infrastructure\Pipeline\AgentRunnerGateway;
use ContentStudio\Tests\Support\KbClassDirectoryFixture;
use ContentStudio\Tests\Support\KbPrescreenFixture;
use ContentStudio\Tests\Support\ModulePublicationForeignFixture;
use ContentStudio\Tests\Support\ModulePublicationOwnerFixture;
use ContentStudio\Tests\Support\ModuleQaAuditRow;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/../Support/ModulePublicationOwnerFixture.php';

/** Real Content LOGIN/FSM/audit/outbox; named external ports, never live provider/principal/financial acceptance. */
#[Group('k1-real')]
final class ModulePrescreenPublicationTest extends ServiceTestCase
{
    use ModulePublicationOwnerFixture;

    private const string ACTOR = '01920000-0000-7000-8000-0000000000b1';

    private const string REVIEWER = '01920000-0000-7000-8000-0000000000b2';

    private KbPrescreenFixture $prescreen;

    private ModulePublicationForeignFixture $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectModuleQa();
        $this->prescreen = new KbPrescreenFixture;
        $this->foreign = new ModulePublicationForeignFixture;
        $this->app->instance(PublicationPrescreen::class, $this->prescreen);
        foreach ([ProductionProvenance::class, AgentTaskReader::class, EntitlementPort::class] as $port) {
            $this->app->instance($port, $this->foreign);
        }
    }

    protected function tearDown(): void
    {
        $this->restoreModulePublicationComponent();
        $this->restoreModuleQa();
        parent::tearDown();
    }

    public function test_production_publisher_preparer_collector_and_helpers_deny_before_sql_and_foreign_io(): void
    {
        $this->scope(function (): void {
            $module = $this->moduleQaMaterial(self::ACTOR);
            $queries = [];
            DB::listen(function ($query) use (&$queries): void {
                $queries[] = $query->sql;
            });
            foreach ([
                ['content.application.content.pipeline.firecontentmoduleedge.execute', fn () => $this->publish($module)],
                ['content.application.content.pipeline.firecontentmoduleedge.execute', fn () => app(PrepareModulePublication::class)->execute($module->id)],
                ['content.application.content.pipeline.firecontentmoduleedge.execute', fn () => app(ModulePublicationBinding::class)->prepare($module->id)],
                ['content.application.content.publication.publicationguards.canPublish', fn () => app(ModulePublicationBinding::class)->accept($module->id, [])],
                ['content.application.content.publication.publicationguards.hasApprovedQaReview', fn () => app(ModulePublicationScope::class)->prepare($module->id)],
                ['content.application.content.publication.publicationguards.hasApprovedQaReview', fn () => app(ModulePublicationScope::class)->assertCurrent($module->id, [])],
                ['content.infrastructure.content.publishedmoduleeloquentreader.isPublished', fn () => app(ModuleReadAuthority::class)->allows($module->id)],
                ['content.application.content.manifest.collectmoduleproductionsnapshot.collect', fn () => app(BuildProductionManifest::class)->forModule($module->id)],
            ] as [$operation, $attempt]) {
                try {
                    $attempt();
                    self::fail('Production must remain closed.');
                } catch (CapabilityUnavailable $error) {
                    self::assertSame($operation, $error->operation);
                    self::assertSame('content', $error->owner);
                    self::assertSame(ServiceCatalog::read('capabilities.json')['capabilities'][$operation]['reason'], $error->reason);
                }
            }
            self::assertSame([], $queries);
            self::assertSame([], $this->foreign->calls);
            self::assertSame([], $this->prescreen->calls);
            self::assertSame(0, CntModulePrescreenRequest::query()->count());
            self::assertSame(0, DB::table('carrier_outbox')->count());
        });
    }

    public function test_final_manifest_requires_fresh_qa_then_actual_atomic_publication_keeps_exact_material(): void
    {
        $this->scope(function (): void {
            $production = ServiceCatalog::read('capabilities.json');
            $this->enableModulePublicationComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            app(ModuleMaterialQa::class)->record($module->id, self::ACTOR, QaReviewVerdict::Rejected, true);
            $source = $this->approve($module, self::REVIEWER);
            $prepared = app(PrepareModulePublication::class)->execute($module->id);
            $manifest = $module->fresh()->production_manifest;
            self::assertSame($source->id, $prepared->source_qa_id);
            self::assertSame(self::REVIEWER, collect($manifest['human_contributions'])->firstWhere('role', 'qa_reviewer')['user_id']);
            self::assertNull(app(ModuleMaterialQa::class)->currentApproved($module->id));
            $this->denied(fn () => $this->publish($module));
            self::assertSame([], $this->prescreen->calls);
            $final = $this->approve($module);
            self::assertSame($prepared->id, app(PrepareModulePublication::class)->execute($module->id)->id);
            $revision = $module->fresh()->material_revision;
            $report = $this->publish($module);
            $request = CntModulePrescreenRequest::query()->firstOrFail();
            self::assertSame('content_runtime', DB::selectOne('SELECT session_user AS login')->login);
            self::assertSame(ContentModuleStatus::Published, $module->fresh()->status);
            self::assertSame($revision, $module->fresh()->material_revision);
            self::assertSame($manifest, $module->fresh()->production_manifest);
            self::assertSame($final->id, $request->qa_id);
            self::assertSame($prepared->material_basis_id, $request->material_basis_id);
            $body = json_decode($request->request['snapshot']['body'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($manifest, $body['material']['module']['production_manifest']);
            self::assertSame($final->material_basis_id, $request->material_basis_id);
            self::assertSame(hash('sha256', $request->request['snapshot']['body']), $request->request['content_hash']);
            self::assertNotEmpty($body['material']['scripts']);
            self::assertNotEmpty($body['material']['scenes']);
            self::assertNotEmpty($body['material']['assets']);
            self::assertArrayHasKey('source', $body['policy']);
            self::assertNotNull($report->manifestCapturedAt);
            self::assertSame(1, ModuleQaAuditRow::query()->where('action', 'content.module.publication_bound')->count());
            self::assertGreaterThanOrEqual(2, DB::table('carrier_outbox')->count());
            self::assertSame(1, CntModulePrescreenObservation::query()->where('kind', 'accepted')->count());
            self::assertNull(app(ModulePublicationContext::class)->prepared);
            $this->restoreModulePublicationComponent();
            self::assertSame($production, ServiceCatalog::read('capabilities.json'));
            $this->denied(fn () => $this->publish($module));
        });
    }

    public static function unclearedLegalSources(): array
    {
        $cases = [];
        foreach ([KbSourceType::SovietTextbook, KbSourceType::ModernTextbook, KbSourceType::Hybrid] as $type) {
            foreach ([KbLegalStatus::Unreviewed, KbLegalStatus::LegalReviewPending, KbLegalStatus::Rejected] as $status) {
                $cases[$type->value.' '.$status->value] = [$type, $status];
            }
        }
        foreach ([KbLegalStatus::LegalReviewPending, KbLegalStatus::Rejected] as $status) {
            $cases['methodology '.$status->value] = [KbSourceType::ExtractedMethodology, $status];
        }
        $cases['legacy approved without rights basis'] = [KbSourceType::ModernTextbook, KbLegalStatus::Approved, 'legal_rights_basis_missing'];

        return $cases;
    }

    #[DataProvider('unclearedLegalSources')]
    public function test_current_qa_and_allowed_prescreen_cannot_replace_source_legal_approval(KbSourceType $type, KbLegalStatus $status, string $reason = 'legal_status_not_approved'): void
    {
        $this->scope(function () use ($type, $status, $reason): void {
            $this->enableModulePublicationComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $source = KbSource::factory()->create(['source_type' => $type->value, 'legal_status' => $status->value, 'created_by' => self::ACTOR]);
            $module->course->kbEntry->update(['source_id' => $source->id]);
            $this->approve($module);
            app(PrepareModulePublication::class)->execute($module->id);
            $review = $this->approve($module);
            $basis = CntModuleMaterialBasis::query()->findOrFail($review->material_basis_id);
            $policy = $basis->policy;
            self::assertSame($review->id, app(ModuleMaterialQa::class)->currentApproved($module->id)?->id);

            $this->denied(fn () => $this->publish($module));

            $report = app(ModulePublicationContext::class)->report;
            self::assertSame('legal', $report->blockingGuard);
            self::assertSame('blocked: '.$reason, $report->legalOutcome);
            self::assertNotEmpty($this->prescreen->calls);
            self::assertSame($status, $source->fresh()->legal_status);
            self::assertSame($policy, $basis->fresh()->policy);
            self::assertSame(0, CntModulePrescreenObservation::query()->where('kind', 'accepted')->count());
            $this->unpublished($module);
        });
    }

    public static function missingAgePolicy(): array
    {
        return ['missing rating' => [null, 'Named basis'], 'missing basis' => ['6+', null]];
    }

    #[DataProvider('missingAgePolicy')]
    public function test_current_qa_and_allowed_prescreen_cannot_replace_missing_age_policy(?string $rating, ?string $basis): void
    {
        $this->scope(function () use ($rating, $basis): void {
            $this->enableModulePublicationComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $module->update(['age_rating' => $rating, 'age_rating_basis' => $basis]);
            $this->approve($module);
            app(PrepareModulePublication::class)->execute($module->id);
            $review = $this->approve($module);
            self::assertSame($review->id, app(ModuleMaterialQa::class)->currentApproved($module->id)?->id);

            $this->denied(fn () => $this->publish($module));

            $report = app(ModulePublicationContext::class)->report;
            self::assertSame('age', $report->blockingGuard);
            self::assertSame('cleared', $report->legalOutcome);
            self::assertSame('cleared', $report->qaOutcome);
            self::assertSame('blocked: age_rating_or_basis_missing', $report->ageOutcome);
            self::assertNotEmpty($this->prescreen->calls);
            self::assertSame($rating, $module->fresh()->age_rating?->value);
            self::assertSame($basis, $module->fresh()->age_rating_basis);
            self::assertSame(0, CntModulePrescreenObservation::query()->where('kind', 'accepted')->count());
            $this->unpublished($module);
        });
    }

    public function test_blank_age_basis_is_rejected_before_changing_current_qa_or_publication(): void
    {
        $this->scope(function (): void {
            $module = $this->ready();
            $review = app(ModuleMaterialQa::class)->currentApproved($module->id);
            self::assertNotNull($review);
            $revision = $module->material_revision;
            $basis = $module->age_rating_basis;
            try {
                app(ClassifyModuleAge::class)->execute($module->id, self::ACTOR, AgeRating::SixPlus, '   ');
                self::fail('The age writer must reject a blank basis.');
            } catch (ModuleAgeClassificationException $error) {
                self::assertStringContainsString('непустого', $error->getMessage());
            }
            try {
                DB::transaction(fn () => $module->update(['age_rating_basis' => '   ']));
                self::fail('The owner constraint must reject a blank basis.');
            } catch (QueryException $error) {
                self::assertSame('23514', $error->getCode());
                self::assertStringContainsString('cnt_modules_age_rating_basis_nonempty', $error->getMessage());
            }
            self::assertSame($basis, $module->fresh()->age_rating_basis);
            self::assertSame($revision, $module->fresh()->material_revision);
            self::assertSame($review->id, app(ModuleMaterialQa::class)->currentApproved($module->id)?->id);
            self::assertSame(0, ModuleQaAuditRow::query()->where('action', 'content.module.age_classified')->count());
            self::assertSame([], $this->prescreen->calls);
            $this->unpublished($module);
        });
    }

    public static function retriedProductionJobs(): array
    {
        return ['assembly' => ['assembly'], 'consistency' => ['consistency_check']];
    }

    #[DataProvider('retriedProductionJobs')]
    public function test_actual_retry_publishes_successful_replacement_and_retains_failed_and_retrying_custody(string $type): void
    {
        $this->scope(function () use ($type): void {
            $this->enableModulePublicationComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $previous = VidGenerationJob::query()->where('module_id', $module->id)->where('job_type', $type)->firstOrFail();
            if ($previous->output_asset_id !== null) {
                VidAsset::query()->whereKey($previous->output_asset_id)->delete();
            }
            $previous->update(['status' => 'failed', 'output_asset_id' => null, 'error' => 'named failed production attempt']);
            $failedReview = app(ModuleMaterialQa::class)->record($module->id, self::ACTOR, QaReviewVerdict::Rejected, false);
            $failedBasis = CntModuleMaterialBasis::query()->findOrFail($failedReview->material_basis_id);
            $failedMaterial = $failedBasis->material;
            $this->foreign->taskStatuses[$previous->ai_task_id] = 'failed';
            $this->foreign->unattestedTasks[] = $previous->ai_task_id;

            // Only the foreign AI/settings ports are doubles; retry, gateway and local dispatch are the owning code.
            $task = (string) Str::uuid7();
            $runner = $this->createMock(AgentRunner::class);
            $runner->expects(self::once())->method('run')->with(self::callback(function (AgentRunRequest $request) use ($module, $previous): bool {
                self::assertSame(0, DB::transactionLevel());
                self::assertSame($module->id, $request->subjectId);
                self::assertSame(['retry' => $previous->id], json_decode($request->input['prompt'], true, flags: JSON_THROW_ON_ERROR));

                return true;
            }))->willReturn(new AgentRunHandle($task, 'queued'));
            $settings = $this->createMock(SettingsPort::class);
            $settings->expects(self::once())->method('resolve')->with('content.max_job_attempts', [])->willReturn(3);
            $replacement = (new RetryGenerationJob(
                agentRunner: new AgentRunnerGateway(runner: $runner, styleProfiles: new ResolveStyleProfile, dispatchJob: new DispatchVidGenerationJob),
                settings: $settings,
            ))->execute($previous->id, (string) Str::uuid7(), [], self::ACTOR);
            self::assertSame(VidJobStatus::Retrying, $previous->fresh()->status);
            self::assertSame(2, $replacement->attempt);
            self::assertSame($task, $replacement->ai_task_id);
            self::assertNotSame($previous->id, $replacement->id);
            self::assertSame(VidJobStatus::Queued, $replacement->status);
            $replacement->update(['status' => 'succeeded']);
            if ($type === 'assembly') {
                $clip = VidAsset::factory()->create(['module_id' => $module->id, 'generation_job_id' => $replacement->id,
                    'storage_ref' => 'component-only/retried-assembly.mp4']);
                $replacement->update(['output_asset_id' => $clip->id]);
            }
            $retained = $previous->fresh()->getAttributes();
            $production = $this->approve($module, self::REVIEWER);
            $preparation = app(PrepareModulePublication::class)->execute($module->id);
            self::assertSame($production->id, $preparation->source_qa_id);
            self::assertNull(app(ModuleMaterialQa::class)->currentApproved($module->id));
            $this->denied(fn () => $this->publish($module));
            self::assertSame([], $this->prescreen->calls);
            $final = $this->approve($module);
            $manifest = $module->fresh()->production_manifest;
            $this->publish($module);

            $request = CntModulePrescreenRequest::query()->firstOrFail();
            $basis = $request->materialBasis;
            self::assertSame('content_runtime', DB::selectOne('SELECT session_user AS login')->login);
            self::assertSame(ContentModuleStatus::Published, $module->fresh()->status);
            self::assertSame($final->id, $request->qa_id);
            self::assertSame($final->material_basis_id, $basis->id);
            self::assertSame($preparation->material_basis_id, $basis->id);
            self::assertSame($manifest, $basis->material['module']['production_manifest']);
            self::assertSame($manifest, $module->fresh()->production_manifest);
            self::assertSame($basis->material_revision, $request->request['object_revision']);
            self::assertSame(hash('sha256', $request->request['snapshot']['body']), $request->request['content_hash']);
            self::assertSame('retrying', collect($basis->material['jobs'])->firstWhere('id', $previous->id)['status']);
            self::assertSame('succeeded', collect($basis->material['jobs'])->firstWhere('id', $replacement->id)['status']);
            self::assertSame($failedMaterial, $failedBasis->fresh()->material);
            self::assertSame('failed', collect($failedMaterial['jobs'])->firstWhere('id', $previous->id)['status']);
            self::assertSame($retained, $previous->fresh()->getAttributes());
            self::assertContains($previous->ai_task_id, array_column($manifest['ai_task_refs'], 'ai_task_id'));
            self::assertContains($task, array_column($manifest['ai_task_refs'], 'ai_task_id'));
            self::assertNotContains(['status', $previous->ai_task_id], $this->foreign->taskReads);
            self::assertContains(['attested', $task], $this->foreign->taskReads);
            self::assertSame(1, CntModulePrescreenObservation::query()->where('kind', 'accepted')->count());
            self::assertSame(1, ModuleQaAuditRow::query()->where('action', 'content.module.publication_bound')->count());
            self::assertGreaterThanOrEqual(2, DB::table('carrier_outbox')->count());
        });
    }

    public static function retainedProductionHistories(): array
    {
        return ['failed' => ['failed'], 'retrying' => ['retrying']];
    }

    #[DataProvider('retainedProductionHistories')]
    public function test_current_attempt_selection_uses_creation_then_id_and_keeps_other_scene_and_type_work(string $historyStatus): void
    {
        $this->scope(function () use ($historyStatus): void {
            $this->enableModulePublicationComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $scene = VidScene::query()->firstOrFail();
            // Insert the old attempt last; neither snapshot UUID order nor the attempt counter selects current work.
            $current = VidGenerationJob::factory()->create(['id' => '01920000-0000-7000-8000-000000000010',
                'module_id' => $module->id, 'scene_id' => $scene->id, 'job_type' => 'video_gen', 'status' => 'succeeded',
                'created_at' => '2026-10-17 12:00:00']);
            $older = VidGenerationJob::factory()->create(['id' => '01920000-0000-7000-8000-000000000020',
                'module_id' => $module->id, 'scene_id' => $scene->id, 'job_type' => 'video_gen', 'status' => $historyStatus,
                'attempt' => 9, 'created_at' => '2026-10-17 11:00:00']);
            $sameTime = VidGenerationJob::factory()->create(['id' => '01920000-0000-7000-8000-000000000009',
                'module_id' => $module->id, 'scene_id' => $scene->id, 'job_type' => 'video_gen', 'status' => $historyStatus,
                'created_at' => '2026-10-17 12:00:00']);
            $clip = VidAsset::factory()->create(['module_id' => $module->id, 'scene_id' => $scene->id, 'generation_job_id' => $current->id]);
            $current->update(['output_asset_id' => $clip->id]);
            $audio = VidGenerationJob::factory()->create(['module_id' => $module->id, 'scene_id' => $scene->id,
                'job_type' => 'tts', 'status' => 'succeeded']);
            $otherScene = VidScene::factory()->create(['storyboard_id' => $scene->storyboard_id, 'sequence' => 2]);
            $other = VidGenerationJob::factory()->create(['module_id' => $module->id, 'scene_id' => $otherScene->id,
                'job_type' => 'video_gen', 'status' => 'succeeded']);
            foreach ([$older, $sameTime] as $old) {
                $this->foreign->taskStatuses[$old->ai_task_id] = 'uncertain';
                $this->foreign->unattestedTasks[] = $old->ai_task_id;
            }
            $this->approve($module);
            app(PrepareModulePublication::class)->execute($module->id);
            $this->approve($module);
            $this->publish($module);
            self::assertSame(ContentModuleStatus::Published, $module->fresh()->status);
            $jobs = CntModulePrescreenRequest::query()->firstOrFail()->materialBasis->material['jobs'];
            self::assertCount(7, $jobs);
            foreach ([$older, $sameTime] as $old) {
                self::assertSame($historyStatus, collect($jobs)->firstWhere('id', $old->id)['status']);
                self::assertNotContains(['status', $old->ai_task_id], $this->foreign->taskReads);
            }
            foreach ([$current, $audio, $other] as $selected) {
                self::assertContains(['status', $selected->ai_task_id], $this->foreign->taskReads);
                self::assertContains(['attested', $selected->ai_task_id], $this->foreign->taskReads);
            }
        });
    }

    public static function currentProductionFailures(): array
    {
        $cases = [];
        foreach (['assembly', 'consistency_check', 'video_gen', 'tts'] as $type) {
            foreach (['queued', 'running', 'failed', 'retrying', 'uncertain', 'unattested'] as $failure) {
                $cases[$type.' '.$failure] = [$type, $failure];
            }
        }

        return $cases;
    }

    #[DataProvider('currentProductionFailures')]
    public function test_latest_work_cannot_hide_behind_older_success_or_another_scene_or_type(string $type, string $failure): void
    {
        $this->scope(function () use ($type, $failure): void {
            $this->enableModulePublicationComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $scene = in_array($type, ['video_gen', 'tts'], true) ? VidScene::query()->firstOrFail() : null;
            VidGenerationJob::query()->where('module_id', $module->id)->update(['created_at' => '2026-10-17 10:00:00']);
            $older = VidGenerationJob::factory()->create(['module_id' => $module->id, 'scene_id' => $scene?->id,
                'job_type' => $type, 'status' => 'succeeded', 'created_at' => '2026-10-17 12:00:00']);
            $selected = VidGenerationJob::factory()->create(['module_id' => $module->id, 'scene_id' => $scene?->id,
                'job_type' => $type, 'status' => 'succeeded', 'created_at' => '2026-10-17 13:00:00']);
            if ($type === 'assembly') {
                $clip = VidAsset::factory()->create(['module_id' => $module->id, 'generation_job_id' => $selected->id]);
                $selected->update(['output_asset_id' => $clip->id]);
                // The original successful assembly is historical and has no selected material output.
                $original = VidGenerationJob::query()->where('module_id', $module->id)->where('job_type', $type)->whereNotIn('id', [$older->id, $selected->id])->firstOrFail();
                VidAsset::query()->whereKey($original->output_asset_id)->delete();
                $original->update(['output_asset_id' => null]);
            }
            if ($scene !== null) {
                $other = VidScene::factory()->create(['storyboard_id' => $scene->storyboard_id, 'sequence' => 2]);
                VidGenerationJob::factory()->create(['module_id' => $module->id, 'scene_id' => $other->id,
                    'job_type' => $type, 'status' => 'succeeded', 'created_at' => '2026-10-17 14:00:00']);
                VidGenerationJob::factory()->create(['module_id' => $module->id, 'scene_id' => $scene->id,
                    'job_type' => $type === 'tts' ? 'video_gen' : 'tts', 'status' => 'succeeded', 'created_at' => '2026-10-17 14:00:00']);
            }
            if (in_array($failure, ['queued', 'running', 'failed', 'retrying'], true)) {
                $selected->update(['status' => $failure]);
            } elseif ($failure === 'uncertain') {
                $this->foreign->taskStatuses[$selected->ai_task_id] = 'uncertain';
            } else {
                $this->foreign->unattestedTasks[] = $selected->ai_task_id;
            }
            $this->approve($module);
            if (in_array($type, ['assembly', 'consistency_check'], true) && ! in_array($failure, ['uncertain', 'unattested'], true)) {
                self::assertNull(app(ModuleMaterialQa::class)->currentApproved($module->id));
                $this->denied(fn () => app(PrepareModulePublication::class)->execute($module->id));
            } else {
                app(PrepareModulePublication::class)->execute($module->id);
                $this->approve($module);
                self::assertNotNull(app(ModuleMaterialQa::class)->currentApproved($module->id));
            }
            $this->denied(fn () => $this->publish($module));
            $this->unpublished($module);
            self::assertSame([], $this->prescreen->calls);
            self::assertSame(0, CntModulePrescreenObservation::query()->count());
        });
    }

    public static function undatedProductionFailures(): array
    {
        $cases = [];
        foreach (['video_gen', 'tts'] as $type) {
            foreach (['failed', 'running', 'uncertain', 'unattested'] as $failure) {
                $cases[$type.' '.$failure] = [$type, $failure];
            }
        }

        return $cases;
    }

    #[DataProvider('undatedProductionFailures')]
    public function test_undated_current_work_cannot_publish_an_older_successful_output(string $type, string $failure): void
    {
        $this->scope(function () use ($type, $failure): void {
            $this->enableModulePublicationComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $scene = VidScene::query()->firstOrFail();
            $older = VidGenerationJob::factory()->create(['id' => '01920000-0000-7000-8000-000000000020',
                'module_id' => $module->id, 'scene_id' => $scene->id, 'job_type' => $type,
                'status' => 'succeeded', 'created_at' => '2026-10-17 12:00:00']);
            $asset = VidAsset::factory()->create(['module_id' => $module->id, 'scene_id' => $scene->id, 'generation_job_id' => $older->id]);
            $older->update(['output_asset_id' => $asset->id]);
            // NULL sorts first in the owning SQL order, even when the dated attempt has a higher UUID.
            $current = VidGenerationJob::factory()->create(['id' => '01920000-0000-7000-8000-000000000010',
                'module_id' => $module->id, 'scene_id' => $scene->id, 'job_type' => $type,
                'status' => in_array($failure, ['failed', 'running'], true) ? $failure : 'succeeded', 'created_at' => null]);
            if ($failure === 'uncertain') {
                $this->foreign->taskStatuses[$current->ai_task_id] = 'uncertain';
            } elseif ($failure === 'unattested') {
                $this->foreign->unattestedTasks[] = $current->ai_task_id;
            }
            self::assertSame($current->id, VidGenerationJob::query()->where('module_id', $module->id)
                ->where('scene_id', $scene->id)->where('job_type', $type)->orderByDesc('created_at')->orderByDesc('id')->value('id'));
            $retained = $current->fresh()->getAttributes();
            $this->approve($module);
            app(PrepareModulePublication::class)->execute($module->id);
            $final = $this->approve($module);
            self::assertSame($final->id, app(ModuleMaterialQa::class)->currentApproved($module->id)?->id);

            try {
                $this->publish($module);
                self::fail('Undated current work must not select a stale successful output.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('incomplete_or_uncertain_ai_output', $error->reason);
            }

            self::assertSame('content_runtime', DB::selectOne('SELECT session_user AS login')->login);
            $jobs = CntModulePrescreenRequest::query()->firstOrFail()->materialBasis->material['jobs'];
            self::assertNull(collect($jobs)->firstWhere('id', $current->id)['created_at']);
            self::assertSame($retained, $current->fresh()->getAttributes());
            self::assertSame('succeeded', collect($jobs)->firstWhere('id', $older->id)['status']);
            self::assertSame($older->id, $asset->fresh()->generation_job_id);
            self::assertSame($asset->id, $older->fresh()->output_asset_id);
            self::assertSame([], $this->prescreen->calls);
            self::assertSame(0, CntModulePrescreenObservation::query()->count());
            $this->unpublished($module);
        });
    }

    public static function materialOutputFailures(): array
    {
        return ['superseded output' => ['superseded'], 'different output' => ['different'], 'uncertain producer' => ['uncertain'], 'unattested producer' => ['unattested']];
    }

    #[DataProvider('materialOutputFailures')]
    public function test_approved_material_cannot_publish_superseded_or_unattested_output_custody(string $failure): void
    {
        $this->scope(function () use ($failure): void {
            $this->enableModulePublicationComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $scene = VidScene::query()->firstOrFail();
            $producer = VidGenerationJob::factory()->create(['module_id' => $module->id, 'scene_id' => $scene->id,
                'job_type' => 'video_gen', 'status' => 'succeeded', 'created_at' => '2026-10-17 12:00:00']);
            $asset = VidAsset::factory()->create(['module_id' => $module->id, 'scene_id' => $scene->id, 'generation_job_id' => $producer->id]);
            $producer->update(['output_asset_id' => $asset->id]);
            if ($failure === 'superseded') {
                VidGenerationJob::factory()->create(['module_id' => $module->id, 'scene_id' => $scene->id,
                    'job_type' => 'video_gen', 'status' => 'succeeded', 'created_at' => '2026-10-17 13:00:00']);
            } elseif ($failure === 'different') {
                $producer->update(['output_asset_id' => null]);
            } elseif ($failure === 'uncertain') {
                $this->foreign->taskStatuses[$producer->ai_task_id] = 'uncertain';
            } else {
                $this->foreign->unattestedTasks[] = $producer->ai_task_id;
            }
            $this->approve($module);
            app(PrepareModulePublication::class)->execute($module->id);
            $this->approve($module);
            self::assertNotNull(app(ModuleMaterialQa::class)->currentApproved($module->id));
            $this->denied(fn () => $this->publish($module));
            $this->unpublished($module);
            self::assertSame([], $this->prescreen->calls);
        });
    }

    public static function negativeVerdicts(): array
    {
        return ['held' => [['verdict' => 'held', 'complete' => false]], 'incomplete' => [['complete' => false]],
            'rejected' => [['verdict' => 'rejected']], 'stale' => [['current' => false]], 'revoked' => [['status' => 'revoked']],
            'bad policy' => [['policy_version' => 0]], 'old revision' => [['object_revision' => 1]],
            'edited' => [['content_out' => 'rewritten bytes']]];
    }

    #[DataProvider('negativeVerdicts')]
    public function test_negative_response_is_retained_without_exposure(array $patch): void
    {
        $this->scope(function () use ($patch): void {
            $module = $this->ready();
            $this->prescreen->onRequest = static fn ($request, $operation, $result) => [...$result, ...$patch];
            $this->denied(fn () => $this->publish($module));
            $this->unpublished($module);
            self::assertSame(1, CntModulePrescreenObservation::query()->where('kind', 'response')->count());
            self::assertSame(0, CntModulePrescreenObservation::query()->where('kind', 'accepted')->count());
        });
    }

    public function test_response_loss_replays_identical_immutable_request_and_operation_without_rebuilding_manifest(): void
    {
        $this->scope(function (): void {
            $module = $this->ready();
            $manifest = $module->fresh()->production_manifest;
            $this->prescreen->onRequest = function ($request, $operation, $result): array {
                $this->prescreen->onRequest = null;
                throw new \RuntimeException('named owner committed response lost');
            };
            $this->denied(fn () => $this->publish($module));
            self::assertSame(1, CntModulePrescreenRequest::query()->count());
            self::assertSame(1, CntModulePrescreenObservation::query()->where('kind', 'error')->count());
            $this->publish($module);
            self::assertSame($this->prescreen->calls[0], $this->prescreen->calls[1]);
            self::assertSame($manifest, $module->fresh()->production_manifest);
            self::assertSame(1, CntModulePrescreenObservation::query()->where('kind', 'accepted')->count());
        });
    }

    public function test_held_completion_confirmation_and_local_rollback_keep_observed_custody_and_exact_retry(): void
    {
        $this->scope(function (): void {
            $module = $this->ready();
            $this->prescreen->onRequest = static fn ($request, $operation, $result) => [...$result, 'verdict' => 'held', 'complete' => false];
            $this->denied(fn () => $this->publish($module));
            $original = $this->prescreen->calls[0][1];
            $this->prescreen->onRequest = null;
            $this->prescreen->results[$original] = [...$this->prescreen->results[$original], 'verdict' => 'allowed', 'complete' => true, 'revision' => 2];
            $audit = app(AuditPort::class);
            $this->app->instance(AuditPort::class, new ModulePublicationAuditFault($audit));
            $this->denied(fn () => $this->publish($module));
            $this->unpublished($module);
            self::assertSame(0, CntModulePrescreenObservation::query()->where('kind', 'accepted')->count());
            self::assertSame(2, CntModulePrescreenObservation::query()->where('kind', 'response')->count());
            $this->app->instance(AuditPort::class, $audit);
            $this->publish($module);
            self::assertNotSame($original, $this->prescreen->calls[1][1]);
            self::assertSame($this->prescreen->calls[1], $this->prescreen->calls[2]);
            self::assertSame($this->prescreen->calls[0][0], $this->prescreen->calls[1][0]);
            self::assertSame(1, ModuleQaAuditRow::query()->where('action', 'content.module.publication_bound')->count());
        });
    }

    public static function changedDuringIo(): array
    {
        return ['material' => ['title'], 'policy' => ['source'], 'QA rejection' => ['qa'], 'scope' => ['scope']];
    }

    #[DataProvider('changedDuringIo')]
    public function test_late_allow_cannot_publish_changed_material_policy_qa_or_scope(string $change): void
    {
        $this->scope(function () use ($change): void {
            $module = $this->ready();
            $this->prescreen->onRequest = function ($request, $operation, $result) use ($module, $change): array {
                match ($change) {
                    'title' => $module->update(['title' => 'changed during owner IO']),
                    // SQL-only policy race probe, matching the owning material/QA invariant tests.
                    'source' => DB::getPdo()->prepare('UPDATE kb_sources SET legal_review_notes = ?')->execute(['changed policy']),
                    'qa' => app(ModuleMaterialQa::class)->record($module->id, self::REVIEWER, QaReviewVerdict::Rejected, true),
                    'scope' => DB::table('kb_entries')->update(['scope_type' => 'org_schools', 'scope_id' => (string) Str::uuid7()]),
                };

                return $result;
            };
            $this->denied(fn () => $this->publish($module));
            $this->unpublished($module);
            self::assertSame(1, CntModulePrescreenObservation::query()->where('kind', 'response')->count());
        });
    }

    public function test_revocation_and_metadata_body_or_policy_change_after_response_deny(): void
    {
        $this->scope(function (): void {
            foreach ([['status' => 'revoked'], ['content_out' => 'metadata must never contain content'], ['policy_version' => 2]] as $patch) {
                $module = $this->ready(enable: $this->publicationBasePath === null);
                $this->prescreen->onStatus = static fn ($result) => [...$result, ...$patch];
                $this->denied(fn () => $this->publish($module));
                $this->unpublished($module);
            }
        });
    }

    public function test_observed_revoke_supersedes_prepared_allow_and_fences_the_local_operation(): void
    {
        $this->scope(function (): void {
            $module = $this->ready();
            $first = app(ModulePublicationBinding::class)->prepare($module->id);
            $this->prescreen->onStatus = static fn ($result) => [...$result, 'status' => 'revoked', 'current' => false];
            $this->denied(fn () => app(ModulePublicationBinding::class)->prepare($module->id));
            $context = app(ModulePublicationContext::class);
            $context->prepared = $first;
            $context->scope = $first['scope'];
            $this->denied(fn () => app(FireContentModuleEdge::class)->execute('module.publish', $module->id, self::ACTOR));
            $this->unpublished($module);
            $this->prescreen->onStatus = null;
            $this->approve($module, self::REVIEWER);
            $this->denied(fn () => $this->publish($module));
            $this->unpublished($module);
        });
    }

    public function test_confirmation_response_loss_keeps_exact_owner_commands(): void
    {
        $this->scope(function (): void {
            $module = $this->ready();
            $this->prescreen->onRequest = static fn ($request, $operation, $result) => [...$result, 'verdict' => 'held', 'complete' => false];
            $this->denied(fn () => $this->publish($module));
            $original = $this->prescreen->calls[0][1];
            $this->prescreen->results[$original] = [...$this->prescreen->results[$original], 'verdict' => 'allowed', 'complete' => true, 'revision' => 2];
            $this->prescreen->onRequest = function ($request, $operation, $result): array {
                $this->prescreen->onRequest = null;
                throw new \RuntimeException('named confirmation committed response lost');
            };
            $this->denied(fn () => $this->publish($module));
            $this->publish($module);
            self::assertNotSame($original, $this->prescreen->calls[1][1]);
            self::assertSame($this->prescreen->calls[1], $this->prescreen->calls[2]);
            self::assertSame(1, CntModulePrescreenObservation::query()->where('kind', 'error')->count());
        });
    }

    public function test_new_qa_fences_old_prepared_operation_without_changing_the_hash_of_identical_material(): void
    {
        $this->scope(function (): void {
            $module = $this->ready();
            $first = app(ModulePublicationBinding::class)->prepare($module->id);
            $latest = $this->approve($module, self::REVIEWER);
            $context = app(ModulePublicationContext::class);
            $context->prepared = $first;
            $context->scope = $first['scope'];
            $this->denied(fn () => app(FireContentModuleEdge::class)->execute('module.publish', $module->id, self::ACTOR));
            $this->unpublished($module);
            $this->publish($module);
            self::assertSame($this->prescreen->calls[0][0], $this->prescreen->calls[1][0]);
            self::assertNotSame($this->prescreen->calls[0][1], $this->prescreen->calls[1][1]);
            self::assertSame($latest->id, CntModulePrescreenRequest::query()->findOrFail(CntModulePrescreenObservation::query()->where('kind', 'accepted')->firstOrFail()->request_id)->qa_id);
        });
    }

    public function test_material_edit_requires_new_manifest_and_explicit_qa_and_never_reuses_old_allow(): void
    {
        $this->scope(function (): void {
            $module = $this->ready();
            $first = app(ModulePublicationBinding::class)->prepare($module->id);
            $old = CntModulePrescreenRequest::query()->findOrFail($first['request_id']);
            $oldRequest = $old->request;
            $module->update(['title' => 'revision two material']);
            $this->denied(fn () => $this->publish($module));
            $this->unpublished($module);
            $this->approve($module);
            app(PrepareModulePublication::class)->execute($module->id);
            $this->approve($module);
            $this->publish($module);
            $accepted = CntModulePrescreenRequest::query()->findOrFail(CntModulePrescreenObservation::query()->where('kind', 'accepted')->firstOrFail()->request_id);
            self::assertGreaterThan($oldRequest['object_revision'], $accepted->request['object_revision']);
            self::assertNotSame($oldRequest['content_hash'], $accepted->request['content_hash']);
            self::assertSame($oldRequest, $old->fresh()->request);
            self::assertSame(2, CntModulePublicationPreparation::query()->count());
        });
    }

    public static function unpaidOrExpired(): array
    {
        return ['expired or missing' => [null], 'id alone has no expiry/capture authority' => ['01920000-0000-7000-8000-0000000000b2']];
    }

    #[DataProvider('unpaidOrExpired')]
    public function test_school_publication_denies_unproved_current_entitlement_even_with_canonical_grant_id(?string $grant): void
    {
        $school = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $grant): void {
            $this->foreign->grant = $grant;
            $module = $this->ready($school);
            $this->denied(fn () => $this->publish($module));
            $this->unpublished($module);
            self::assertContains('creditGrant', $this->foreign->calls);
            self::assertSame($school, CntModulePrescreenRequest::query()->firstOrFail()->request['school_id']);
        });
    }

    public function test_class_preparation_uses_named_school_port_outside_sql_and_never_platform_fallback(): void
    {
        $school = (string) Str::uuid7();
        $class = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $class): void {
            $this->enableModulePublicationComponent();
            $this->app->instance(ClassDirectory::class, new KbClassDirectoryFixture([$class => $school]));
            $module = $this->moduleQaMaterial(self::ACTOR, $school);
            DB::table('kb_entries')->update(['scope_type' => 'org_classes', 'scope_id' => $class]);
            $this->approve($module);
            app(PrepareModulePublication::class)->execute($module->id);
            $this->approve($module);
            $prepared = app(ModulePublicationBinding::class)->prepare($module->id);
            self::assertSame($school, $prepared['scope']['school_id']);
            self::assertFalse($prepared['financial']);
            $this->app->instance(ClassDirectory::class, new KbClassDirectoryFixture([]));
            $this->denied(fn () => $this->publish($module));
            $this->unpublished($module);
        });
    }

    public function test_uncertain_ai_and_missing_provenance_cannot_become_publication(): void
    {
        $this->scope(function (): void {
            $module = $this->ready();
            foreach (['uncertain', 'running', 'failed'] as $status) {
                $this->foreign->taskStatus = $status;
                $this->denied(fn () => $this->publish($module));
                $this->unpublished($module);
            }
            self::assertSame([], $this->prescreen->calls);
            $other = $this->moduleQaMaterial(self::ACTOR);
            $this->approve($other);
            $this->foreign->missingProvenance = true;
            $this->denied(fn () => app(PrepareModulePublication::class)->execute($other->id));
            self::assertNull($other->fresh()->production_manifest);
        });
    }

    public function test_final_manifest_preparation_fences_material_edits_during_foreign_provenance(): void
    {
        $this->scope(function (): void {
            $this->enableModulePublicationComponent();
            $module = $this->moduleQaMaterial(self::ACTOR);
            $this->approve($module);
            $this->foreign->onRead = function ($method) use ($module): void {
                if ($method === 'taskSummaries') {
                    $module->update(['title' => 'concurrent provenance edit']);
                }
            };
            $this->denied(fn () => app(PrepareModulePublication::class)->execute($module->id));
            self::assertNull($module->fresh()->production_manifest);
            self::assertSame(0, CntModulePublicationPreparation::query()->count());
        });
    }

    public function test_caller_transaction_cannot_run_owner_io_and_direct_fsm_cannot_skip_preparation(): void
    {
        $this->scope(function (): void {
            $module = $this->ready();
            $this->denied(fn () => DB::transaction(fn () => $this->publish($module)));
            $this->denied(fn () => app(FireContentModuleEdge::class)->execute('module.publish', $module->id, self::ACTOR));
            $this->unpublished($module);
            self::assertSame([], $this->prescreen->calls);
        });
    }

    public function test_actual_publisher_uses_unchanged_authenticated_http_request_and_metadata_protocol(): void
    {
        $this->scope(function (): void {
            $module = $this->ready();
            $contracts = dirname(__DIR__, 5).'/contracts';
            $autoload = dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
            $server = (new DoubleServer($contracts, 'moderation', 'content', storage_path('module-wire'), $autoload))->start();
            try {
                $result = ['prescreen_id' => (string) Str::uuid7(), 'verdict' => 'allowed', 'status' => 'active',
                    'complete' => true, 'current' => true, 'object_revision' => $module->material_revision,
                    'policy_version' => 3, 'revision' => 1, 'held_id' => null, 'reasons' => []];
                $server->plan(['moderation.prescreen.request' => ['scenario' => 'success', 'data' => ['result' => $result]],
                    'moderation.prescreen.status' => ['scenario' => 'success', 'data' => ['result' => $result]]]);
                $context = static fn ($purpose, $school) => new CallContext(CallContext::uuid(), CallContext::uuid(),
                    ['type' => 'platform', 'owner' => 'moderation', 'id' => null, 'purpose' => $purpose]);
                $this->app->instance(PublicationPrescreen::class, new HttpPublicationPrescreen(new WireClient(new ContractCatalog($contracts), $server->endpoint()), $context));
                $this->publish($module);
                self::assertSame(ContentModuleStatus::Published, $module->fresh()->status);
                $accepted = CntModulePrescreenObservation::query()->where('kind', 'accepted')->firstOrFail();
                self::assertSame(3, $accepted->result['verdict']['policy_version']);
                self::assertSame('cnt_module', CntModulePrescreenRequest::query()->firstOrFail()->request['object_type']);
            } finally {
                $server->stop();
            }
        });
    }

    public function test_publication_lock_conflicts_with_independent_material_writer_then_freezes_published_bytes(): void
    {
        $this->scope(function (): void {
            $module = $this->ready();
            $config = DB::connection()->getConfig();
            $pdo = new \PDO('pgsql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'], $config['username'], $config['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('SET search_path TO content');
            $pdo->exec("SET lock_timeout = '100ms'");
            $observed = false;
            $audit = app(AuditPort::class);
            $this->app->instance(AuditPort::class, new ModulePublicationAuditFault($audit, function () use ($module, $pdo, &$observed): void {
                try {
                    $pdo->prepare('UPDATE cnt_modules SET title = ? WHERE id = ?')->execute(['concurrent edit', $module->id]);
                    self::fail('The module lock must fence the independent writer.');
                } catch (\PDOException $error) {
                    self::assertSame('55P03', $error->getCode());
                    $observed = true;
                }
            }, false));
            $this->publish($module);
            self::assertTrue($observed);
            self::assertSame(ContentModuleStatus::Published, $module->fresh()->status);
            try {
                $pdo->prepare('UPDATE cnt_modules SET title = ? WHERE id = ?')->execute(['post-publication edit', $module->id]);
                self::fail('Published bytes must remain immutable.');
            } catch (\PDOException $error) {
                self::assertSame('23514', $error->getCode());
            }
        });
    }

    public function test_empty_migration_rollback_reinstall_does_not_fabricate_historical_approval(): void
    {
        $this->scope(function (): void {
            $this->restoreModuleQa();
            $withdrawal = require dirname(__DIR__, 2).'/database/migrations/2026_10_17_080000_create_module_revision_withdrawals.php';
            $withdrawal->down();
            $this->migration()->down();
            self::assertFalse(Schema::hasTable('cnt_module_prescreen_requests'));
            $this->migration()->up();
            $withdrawal->up();
            self::assertTrue(Schema::hasTable('cnt_module_prescreen_requests'));
            self::assertSame(0, CntModulePrescreenObservation::query()->count());
            self::assertSame(0, CntQaReview::query()->count());
        });
    }

    public static function usedPublicationCustody(): array
    {
        return ['manifest prepared' => ['preparation'], 'request before foreign failure' => ['request'], 'verdict observed' => ['observation']];
    }

    #[DataProvider('usedPublicationCustody')]
    public function test_used_custody_is_append_only_and_survives_rollback(string $stage): void
    {
        $this->scope(function () use ($stage): void {
            $module = $this->ready();
            if ($stage === 'request') {
                $this->foreign->taskStatus = 'uncertain';
                $this->denied(fn () => app(ModulePublicationBinding::class)->prepare($module->id));
            } elseif ($stage === 'observation') {
                app(ModulePublicationBinding::class)->prepare($module->id);
            }
            $rows = [CntModulePublicationPreparation::query()->firstOrFail(),
                CntModulePrescreenRequest::query()->first(), CntModulePrescreenObservation::query()->first()];
            foreach (array_filter($rows) as $row) {
                foreach ([fn () => DB::getPdo()->prepare('UPDATE '.$row->getTable().' SET school_id = ? WHERE id = ?')->execute([(string) Str::uuid7(), $row->id]), fn () => $row->delete()] as $attempt) {
                    try {
                        DB::transaction($attempt);
                        self::fail('Used custody must be immutable.');
                    } catch (\PDOException $error) {
                        self::assertSame('23514', $error->getCode());
                    }
                }
            }
            $this->restoreModulePublicationComponent();
            $this->restoreModuleQa();
            try {
                $this->migration()->down();
                self::fail('Used rollback must preserve custody.');
            } catch (\PDOException $error) {
                self::assertSame('23514', $error->getCode());
            }
            foreach (array_filter($rows) as $row) {
                self::assertNotNull($row->fresh());
            }
            self::assertTrue(Schema::hasTable('cnt_module_prescreen_observations'));
        });
    }

    private function migration(): object
    {
        return require dirname(__DIR__, 2).'/database/migrations/2026_10_17_070000_create_module_publication_custody.php';
    }

    private function scope(callable $callback): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), $callback);
    }

    private function ready(?string $school = null, bool $enable = true): CntModule
    {
        if ($enable) {
            $this->enableModulePublicationComponent();
        }
        $module = $this->moduleQaMaterial(self::ACTOR, $school);
        $this->approve($module);
        app(PrepareModulePublication::class)->execute($module->id);
        $this->approve($module);

        return $module->refresh();
    }

    private function approve(CntModule $module, string $reviewer = self::ACTOR): CntQaReview
    {
        return app(ModuleMaterialQa::class)->record($module->id, $reviewer, QaReviewVerdict::Approved, true);
    }

    private function publish(CntModule $module): PublicationReport
    {
        return app(PublishModule::class)->execute($module->id, self::ACTOR);
    }

    private function unpublished(CntModule $module): void
    {
        self::assertSame(ContentModuleStatus::QaPending, $module->fresh()->status);
        self::assertSame(0, ModuleQaAuditRow::query()->where('action', 'content.module.publication_bound')->count());
        self::assertSame(0, DB::table('carrier_outbox')->count());
    }

    private function denied(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('Publication must fail closed.');
        } catch (CapabilityUnavailable|\LogicException|\RuntimeException $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }
}

final readonly class ModulePublicationAuditFault implements AuditPort
{
    public function __construct(private AuditPort $real, private ?\Closure $onBound = null, private bool $fail = true) {}

    public function write(AuditRecord $record): AuditKey
    {
        if ($record->action === 'content.module.publication_bound') {
            ($this->onBound ?? static fn () => null)();
            if ($this->fail) {
                throw new \RuntimeException('named local publication rollback');
            }
        }

        return $this->real->write($record);
    }

    public function sensitiveRead(AuditRecord $record, callable $read): mixed
    {
        return $this->real->sensitiveRead($record, $read);
    }

    public function find(AuditKey $key): ?AuditRecord
    {
        return $this->real->find($key);
    }
}
