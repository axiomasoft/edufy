<?php

declare(strict_types=1);

use ContentStudio\Application\Content\Publication\PublishModule;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntTemplate;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Infrastructure\Detectors\PublishedContentWithoutLegalApprovalDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('ContentEngineInvariants');

beforeEach(function (): void {
    contentInvariantBindAudit();
    seedContentPipeline();
    $this->school = contentPipelineSchool();
    contentPipelineConfigureProviders(school: $this->school);
    gateSchoolAccount(school: $this->school, balance: '500.0000');
    grantPublicationEntitlement(school: $this->school);
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('ContentEngineInvariants inv 67', function (): void {
    it('publishes only when the kb legal gate is cleared', function (): void {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
            $module = contentPipelineModule(school: $this->school);
            $module = contentInvariantWalkToQaPending(school: $this->school, module: $module);
            contentInvariantPublishModule(module: $module, school: $this->school);
        });

        expect(contentRunDetector(fn () => app(PublishedContentWithoutLegalApprovalDetector::class)->moduleIds()))->toBe([]);
    });

    it('detector lists published modules tied to protected sources lacking legal approval', function (): void {
        $moduleId = app(TenantContext::class)->runFor(TenantKey::platform(), function (): string {
            $school = contentPipelineSchool();
            $source = KbSource::factory()->create([
                'source_type' => KbSourceType::ModernTextbook->value,
                'legal_status' => KbLegalStatus::Rejected->value,
            ]);
            $entry = KbEntry::factory()->create([
                'source_id' => $source->id,
                'scope_type' => 'org_schools',
                'scope_id' => $school->id,
            ]);
            $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id]);
            $module = publishedCntModuleFixture(['course_id' => $course->id]);
            attachApprovedQaReview(module: $module);

            return $module->id;
        });

        expect(contentRunDetector(fn () => app(PublishedContentWithoutLegalApprovalDetector::class)->moduleIds()))->toBe([$moduleId]);
    });

    it('negative ritual: publication guard blocks uncleared legal sources', function (): void {
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
            $source = KbSource::factory()->create([
                'source_type' => KbSourceType::Hybrid->value,
                'legal_status' => KbLegalStatus::LegalReviewPending->value,
            ]);
            $entry = KbEntry::factory()->create([
                'source_id' => $source->id,
                'scope_type' => 'org_schools',
                'scope_id' => $this->school->id,
            ]);
            $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id]);
            CntTemplate::factory()->count(3)->create();
            $module = CntModule::factory()->create([
                'course_id' => $course->id,
                'status' => ContentModuleStatus::Decomposed->value,
            ]);
            $module = contentInvariantWalkToQaPending(school: $this->school, module: $module);
            contentPipelineConfigureProviders(school: $this->school);
            attachApprovedQaReview(module: $module);
            classifyModuleForPublication(module: $module, actor: User::factory()->create());

            expect(fn () => app(PublishModule::class)->execute(moduleId: $module->id))
                ->toThrow(LogicException::class, 'Guard отклонил переход.');
        });
    });
});
