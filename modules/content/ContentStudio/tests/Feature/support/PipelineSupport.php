<?php

declare(strict_types=1);

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Database\Seeders\AiAgentsSeeder;
use ContentStudio\Application\Content\Pipeline\GenerateScript;
use ContentStudio\Application\Content\Pipeline\GenerateStoryboard;
use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntTemplate;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Infrastructure\Providers\FakeTtsAdapter;
use ContentStudio\Infrastructure\Providers\FakeVideoGenAdapter;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\Storage;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\School;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;

require_once dirname(__DIR__, 6).'/modules/commerce/Billing/tests/Feature/Gate/support.php';

function seedContentPipeline(): void
{
    test()->seed(SetScopeLevelsSeeder::class);
    test()->seed(SetDefinitionsSeeder::class);
    test()->seed(SchoolOrgScopeLevelsSeeder::class);
    test()->seed(AiAgentsSeeder::class);
    app(EnsureTaskPartitions::class)->execute();
    config(['aicore.llm.driver' => 'fake']);
}

function contentPipelineSchool(): School
{
    return School::factory()->create();
}

function contentPipelineScope(School $school): array
{
    return ['school' => $school->id];
}

function contentPipelineModule(School $school): CntModule
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($school): CntModule {
        $entry = KbEntry::factory()->create([
            'scope_type' => 'org_schools',
            'scope_id' => $school->id,
        ]);
        $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id]);
        CntTemplate::factory()->count(3)->create();

        return CntModule::factory()->create(['course_id' => $course->id]);
    });
}

function contentPipelineConfigureProviders(School $school): void
{
    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        $settings = app(SettingsPort::class);
        $settings->put(key: 'content.default_video_provider', level: 'school', scopeId: $school->id, value: FakeVideoGenAdapter::ADAPTER_NAME);
        $settings->put(key: 'content.default_tts_provider', level: 'school', scopeId: $school->id, value: FakeTtsAdapter::ADAPTER_NAME_RU);
        $settings->put(key: 'content.allow_cross_border_generation', level: 'school', scopeId: $school->id, value: true);
    });
}

function contentPipelineActor(): User
{
    return User::factory()->create();
}

function contentPipelinePrepareAssemblyArtifact(string $moduleId): void
{
    Storage::disk(config('filesystems.default'))->put('assembled/'.$moduleId, 'fake-assembly-bytes');
}

function contentPipelineRunScriptAndStoryboard(School $school, CntModule $module, ?User $actor = null): User
{
    $actor ??= contentPipelineActor();
    $scope = contentPipelineScope(school: $school);
    app(GenerateScript::class)->execute(
        moduleId: $module->id,
        schoolId: $school->id,
        scopeIds: $scope,
        actorId: $actor->id,
    );
    app(GenerateStoryboard::class)->execute(moduleId: $module->id, actorId: $actor->id);

    return $actor;
}
