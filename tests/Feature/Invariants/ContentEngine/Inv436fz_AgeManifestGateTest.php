<?php

declare(strict_types=1);

use ContentStudio\Application\Content\Publication\ContentAcceptanceCheck;
use ContentStudio\Application\Content\Publication\ContentPublicationReport;
use ContentStudio\Application\Content\Publication\PublishModule;
use ContentStudio\Infrastructure\Detectors\PublishedWithoutAgeManifestDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('ContentEngineInvariants');

beforeEach(function (): void {
    contentInvariantBindAudit();
    seedContentPipeline();
    $this->school = contentPipelineSchool();
    $this->module = contentPipelineModule(school: $this->school);
    contentPipelineConfigureProviders(school: $this->school);
    gateSchoolAccount(school: $this->school, balance: '500.0000');
    grantPublicationEntitlement(school: $this->school);
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('ContentEngineInvariants 436-ФЗ', function (): void {
    it('keeps age rating, basis, and manifest on published modules', function (): void {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
            $module = contentInvariantWalkToQaPending(school: $this->school, module: $this->module);
            $published = contentInvariantPublishModule(module: $module, school: $this->school);
            expect($published->age_rating)->not->toBeNull()
                ->and($published->age_rating_basis)->not->toBeNull()
                ->and($published->production_manifest)->toBeArray();
        });

        expect(contentRunDetector(fn () => app(PublishedWithoutAgeManifestDetector::class)->violationCount()))->toBe(0)
            ->and(app(ContentAcceptanceCheck::class)->passes())->toBeTrue();
    });

    it('detector counts published modules missing age rating or manifest', function (): void {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            DB::statement('ALTER TABLE cnt_modules DROP CONSTRAINT IF EXISTS cnt_modules_published_publication_check');
            publishedCntModuleFixture([
                'age_rating' => null,
                'age_rating_basis' => null,
                'production_manifest' => null,
            ]);
        });

        expect(contentRunDetector(fn () => app(PublishedWithoutAgeManifestDetector::class)->violationCount()))->toBeGreaterThanOrEqual(1)
            ->and(app(ContentPublicationReport::class)->violatingPublishedModuleCount())->toBeGreaterThanOrEqual(1);
    });

    it('negative ritual: publication guard blocks missing age classification', function (): void {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
            $module = contentInvariantWalkToQaPending(school: $this->school, module: $this->module);
            attachApprovedQaReview(module: $module);

            expect(fn () => app(PublishModule::class)->execute(moduleId: $module->id))
                ->toThrow(LogicException::class, 'Guard отклонил переход.');
        });
    });
});
