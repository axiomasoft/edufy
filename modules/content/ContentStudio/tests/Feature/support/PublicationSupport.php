<?php

declare(strict_types=1);

use Billing\Domain\Models\CreditAccount;
use ContentStudio\Application\Content\Classification\ClassifyModuleAge;
use ContentStudio\Application\Content\Manifest\CollectModuleProductionSnapshot;
use ContentStudio\Application\Content\Pipeline\AssembleModule;
use ContentStudio\Application\Content\Pipeline\DispatchGenerationJobs;
use ContentStudio\Application\Content\Pipeline\GenerateScript;
use ContentStudio\Application\Content\Pipeline\GenerateStoryboard;
use ContentStudio\Application\Content\Pipeline\RunConsistencyCheck;
use ContentStudio\Application\Content\Pipeline\SubmitForQa;
use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Domain\Content\ValueObjects\ProductionManifest;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use SchoolOrg\Domain\Models\School;

require_once dirname(__DIR__, 6).'/modules/commerce/Billing/tests/Feature/Grants/support.php';
require_once __DIR__.'/PipelineSupport.php';

function minimalProductionManifestPayload(): array
{
    return (new ProductionManifest(
        schemaVersion: ProductionManifest::CURRENT_SCHEMA_VERSION,
        aiGenerated: false,
        disclosureText: CollectModuleProductionSnapshotDisclosure(),
        models: [],
        aiTaskRefs: [],
        humanContributions: [],
        builtAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
    ))->toArray();
}

function CollectModuleProductionSnapshotDisclosure(): string
{
    return CollectModuleProductionSnapshot::DISCLOSURE_TEXT;
}

function publishedCntModuleFixture(array $overrides = []): CntModule
{
    return CntModule::factory()->create([
        'status' => ContentModuleStatus::Published->value,
        'age_rating' => AgeRating::SixPlus->value,
        'age_rating_basis' => 'fixture basis',
        'production_manifest' => minimalProductionManifestPayload(),
        ...$overrides,
    ]);
}

function attachApprovedQaReview(CntModule $module, ?User $reviewer = null): CntQaReview
{
    return CntQaReview::factory()->create([
        'module_id' => $module->id,
        'reviewed_by' => ($reviewer ?? User::factory()->create())->id,
        'verdict' => QaReviewVerdict::Approved->value,
    ]);
}

function walkContentModuleToQaPending(School $school, CntModule $module): CntModule
{
    $scope = contentPipelineScope(school: $school);

    $actor = contentPipelineActor();

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($module, $school, $scope, $actor): void {
        app(GenerateScript::class)->execute(
            moduleId: $module->id,
            schoolId: $school->id,
            scopeIds: $scope,
            actorId: $actor->id,
        );
        app(GenerateStoryboard::class)->execute(moduleId: $module->id, actorId: $actor->id);
        app(DispatchGenerationJobs::class)->execute(moduleId: $module->id, schoolId: $school->id, scopeIds: $scope);
        contentPipelinePrepareAssemblyArtifact(moduleId: $module->id);
        app(RunConsistencyCheck::class)->execute(moduleId: $module->id, schoolId: $school->id, scopeIds: $scope);
        app(AssembleModule::class)->execute(moduleId: $module->id, schoolId: $school->id, scopeIds: $scope);
        app(SubmitForQa::class)->execute(moduleId: $module->id);
    });

    return $module->fresh();
}

function classifyModuleForPublication(CntModule $module, User $actor): void
{
    app(ClassifyModuleAge::class)->execute(
        moduleId: $module->id,
        actorId: $actor->id,
        rating: AgeRating::SixPlus,
        basis: 'QA classification basis for publication.',
    );
}

function grantPublicationEntitlement(School $school): void
{
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($school): void {
        $account = CreditAccount::query()
            ->where('holder_type', $school->getMorphClass())
            ->where('holder_id', $school->id)
            ->firstOrFail();
        grantsAiCreditsEntitlement(account: $account);
    });
}
