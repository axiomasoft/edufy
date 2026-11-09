<?php

declare(strict_types=1);

namespace Tests\System\Fixtures;

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Database\Seeders\AiAgentsSeeder;
use Billing\Database\Factories\BillingRecords;
use Billing\Domain\Enums\EntitlementFeature;
use ContentStudio\Application\Content\Classification\ClassifyModuleAge;
use ContentStudio\Application\Content\Pipeline\AssembleModule;
use ContentStudio\Application\Content\Pipeline\DecomposeCourse;
use ContentStudio\Application\Content\Pipeline\DispatchGenerationJobs;
use ContentStudio\Application\Content\Pipeline\GenerateScript;
use ContentStudio\Application\Content\Pipeline\GenerateStoryboard;
use ContentStudio\Application\Content\Pipeline\RunConsistencyCheck;
use ContentStudio\Application\Content\Pipeline\SubmitForQa;
use ContentStudio\Application\Content\Publication\PublishModule;
use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Domain\Content\Models\CntTemplate;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
use ContentStudio\Domain\Knowledge\ValueObjects\ExtractionChecklist;
use ContentStudio\Infrastructure\Providers\FakeTtsAdapter;
use ContentStudio\Infrastructure\Providers\FakeVideoGenAdapter;
use Contingent\Contracts\PrescreenPort;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Database\Factories\UserRecords;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Database\Factories\OrgRecords;

/** Cross-service demo scenario (content+ai+commerce+identity+school+platform); moved out of ContentStudio in A2.5 — system contour, pending:A5.1. */
final class ContentDemoCourseSeeder extends Seeder
{
    public const DEMO_COURSE_TITLE = 'Демо видео-курс: математика 7 класс';

    public function run(): void
    {
        config(['aicore.llm.driver' => 'fake']);
        $this->call(SetScopeLevelsSeeder::class);
        $this->call(SetDefinitionsSeeder::class);
        $this->call(SchoolOrgScopeLevelsSeeder::class);
        $this->call(AiAgentsSeeder::class);
        app(EnsureTaskPartitions::class)->execute();

        $prescreen = \Mockery::mock(PrescreenPort::class);
        $prescreen->shouldReceive('start')->andReturn(['verdict' => 'allow']);
        app()->instance(PrescreenPort::class, $prescreen);

        $school = OrgRecords::school();
        $actor = UserRecords::create();
        $reviewer = UserRecords::create();

        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $actor, $reviewer): void {
            $settings = app(SettingsPort::class);
            $settings->put(key: 'content.default_video_provider', level: 'school', scopeId: $school->id, value: FakeVideoGenAdapter::ADAPTER_NAME);
            $settings->put(key: 'content.default_tts_provider', level: 'school', scopeId: $school->id, value: FakeTtsAdapter::ADAPTER_NAME_RU);
            $settings->put(key: 'content.allow_cross_border_generation', level: 'school', scopeId: $school->id, value: true);

            $account = BillingRecords::firstOrCreateAccount(
                attributes: [
                    'holder_type' => $school->getMorphClass(),
                    'holder_id' => $school->id,
                ],
                values: ['balance' => '500.0000'],
            );
            BillingRecords::entitlement([
                'account_id' => $account->id,
                'feature_code' => EntitlementFeature::AiCredits->value,
                'enabled' => true,
                'value' => '500.0000',
                'reset_interval' => 'month',
            ]);

            $courseId = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($school, $actor): string {
                $discipline = OrgRecords::firstOrCreateDiscipline(
                    code: KbDemoCorpusSeeder::DEMO_DISCIPLINE_CODE,
                    values: ['name' => 'Демо: математика (7 класс)', 'is_active' => true],
                );
                $topic = KbTopic::query()->firstOrCreate(
                    attributes: ['topic_key' => KbDemoCorpusSeeder::DEMO_TOPIC_KEYS[0]],
                    values: [
                        'title' => 'Демо тема: линейные уравнения',
                        'discipline_id' => $discipline->id,
                        'default_age_min' => 12,
                        'default_age_max' => 13,
                        'is_active' => true,
                    ],
                );
                $source = KbSource::query()->firstOrCreate(
                    attributes: ['title' => 'Демо-курс: извлечённая методика'],
                    values: [
                        'source_type' => KbSourceType::ExtractedMethodology->value,
                        'legal_status' => 'unreviewed',
                        'extraction_method' => (new ExtractionChecklist(
                            ownWords: true,
                            ownExamples: true,
                            ownTypology: true,
                            multiSourceSynthesis: true,
                            noSourceStructureReproduction: true,
                        ))->toArray(),
                        'created_by' => $actor->id,
                    ],
                );
                $entry = KbEntry::factory()->create([
                    'topic_id' => $topic->id,
                    'source_id' => $source->id,
                    'scope_type' => 'org_schools',
                    'scope_id' => $school->id,
                    'status' => KbEntryStatus::Draft->value,
                    'created_by' => $actor->id,
                ]);
                CntTemplate::factory()->count(3)->create();
                $course = CntCourse::factory()->create([
                    'kb_entry_id' => $entry->id,
                    'discipline_id' => $discipline->id,
                    'title' => self::DEMO_COURSE_TITLE,
                ]);

                return $course->id;
            });

            $scope = ['school' => $school->id];
            $module = app(DecomposeCourse::class)->execute(courseId: $courseId, sequence: 1, title: 'Модуль 1: введение');

            app(GenerateScript::class)->execute(
                moduleId: $module->id,
                schoolId: $school->id,
                scopeIds: $scope,
                actorId: $actor->id,
            );
            app(GenerateStoryboard::class)->execute(moduleId: $module->id, actorId: $actor->id);
            app(DispatchGenerationJobs::class)->execute(moduleId: $module->id, schoolId: $school->id, scopeIds: $scope);
            $defaultDisk = config('filesystems.default');
            if (! is_string($defaultDisk)) {
                throw new \RuntimeException('Демо-курс: не задан диск файловой системы.');
            }
            Storage::disk($defaultDisk)->put('assembled/'.$module->id, 'demo-assembly-bytes');
            app(RunConsistencyCheck::class)->execute(moduleId: $module->id, schoolId: $school->id, scopeIds: $scope);
            app(AssembleModule::class)->execute(moduleId: $module->id, schoolId: $school->id, scopeIds: $scope);
            app(SubmitForQa::class)->execute(moduleId: $module->id);

            CntQaReview::factory()->create([
                'module_id' => $module->id,
                'reviewed_by' => $reviewer->id,
                'verdict' => QaReviewVerdict::Approved->value,
            ]);
            app(ClassifyModuleAge::class)->execute(
                moduleId: $module->id,
                actorId: $reviewer->id,
                rating: AgeRating::SixPlus,
                basis: 'Демо-классификация 436-ФЗ для приёмочного курса.',
            );
            app(PublishModule::class)->execute(moduleId: $module->id);

            $publishedModule = $module->fresh();
            if ($publishedModule === null || $publishedModule->status !== ContentModuleStatus::Published) {
                throw new \RuntimeException('Демо-курс не прошёл публикацию через FSM.');
            }
        });
    }
}
