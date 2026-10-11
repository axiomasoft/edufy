<?php

declare(strict_types=1);

use ContentStudio\Application\Content\Publication\PublishModule;
use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Infrastructure\Detectors\PublishedWithoutApprovedQaDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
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

describe('ContentEngineInvariants inv 64', function (): void {
    it('publishes only with approved qa review', function (): void {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
            $module = contentInvariantWalkToQaPending(school: $this->school, module: $this->module);
            contentInvariantPublishModule(module: $module, school: $this->school);
        });

        expect(contentRunDetector(fn () => app(PublishedWithoutApprovedQaDetector::class)->moduleIds()))->toBe([]);
    });

    it('detector lists published modules without approved qa', function (): void {
        $moduleId = app(TenantContext::class)->runFor(TenantKey::platform(), function (): string {
            $module = publishedCntModuleFixture();
            DB::table('cnt_qa_reviews')->where('module_id', $module->id)->update(['verdict' => QaReviewVerdict::NeedsRework->value]);

            return $module->id;
        });

        expect(contentRunDetector(fn () => app(PublishedWithoutApprovedQaDetector::class)->moduleIds()))->toBe([$moduleId]);
    });

    it('negative ritual: publication guard blocks missing qa approval', function (): void {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
            $module = contentInvariantWalkToQaPending(school: $this->school, module: $this->module);
            classifyModuleForPublication(module: $module, actor: User::factory()->create());

            expect(fn () => app(PublishModule::class)->execute(moduleId: $module->id))
                ->toThrow(LogicException::class, 'Guard отклонил переход.');
        });
    });
});
