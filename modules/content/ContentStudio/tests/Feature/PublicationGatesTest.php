<?php

declare(strict_types=1);

use Billing\Domain\Enums\EntitlementFeature;
use Billing\Domain\Models\Entitlement;
use ContentStudio\Application\Content\Publication\ModulePublicationContext;
use ContentStudio\Application\Content\Publication\PublishModule;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/support/PublicationSupport.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    seedContentPipeline();
    $this->auditWrites = [];
    app()->instance(AuditPort::class, new class($this) implements AuditPort
    {
        public function __construct(private object $test) {}

        public function write(AuditRecord $record): AuditKey
        {
            $this->test->auditWrites[] = $record;

            return new AuditKey(id: count($this->test->auditWrites), createdAt: new DateTimeImmutable);
        }

        public function sensitiveRead(AuditRecord $record, callable $read): mixed
        {
            return $read();
        }

        public function find(AuditKey $key): ?AuditRecord
        {
            return null;
        }
    });
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('allows platform-scope publication and records inv 45 as n/a in the report', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $entry = KbEntry::factory()->create([
            'scope_type' => null,
            'scope_id' => null,
            'source_id' => null,
        ]);
        $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id]);
        $module = CntModule::factory()->create([
            'course_id' => $course->id,
            'status' => ContentModuleStatus::QaPending->value,
            'age_rating' => '6+',
            'age_rating_basis' => 'platform basis',
        ]);
        attachApprovedQaReview(module: $module);

        $report = app(PublishModule::class)->execute(moduleId: $module->id);

        expect($module->fresh()->status)->toBe(ContentModuleStatus::Published)
            ->and($report->entitlementLine())->toBe('инв. 45 — n/a (platform-scope, держателя нет)');
    });
});

it('rejects school-scope publication when the holder lacks entitlement', function (): void {
    $school = contentPipelineSchool();
    contentPipelineConfigureProviders(school: $school);
    $account = gateSchoolAccount(school: $school, balance: '100.0000');
    Entitlement::factory()->create([
        'account_id' => $account->id,
        'feature_code' => EntitlementFeature::AiCredits->value,
        'enabled' => false,
        'value' => '100.0000',
        'reset_interval' => 'month',
    ]);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        $module = contentPipelineModule(school: $school);
        $module = walkContentModuleToQaPending(school: $school, module: $module);
        attachApprovedQaReview(module: $module);
        classifyModuleForPublication(module: $module, actor: User::factory()->create());

        expect(fn () => app(PublishModule::class)->execute(moduleId: $module->id))
            ->toThrow(LogicException::class, 'Guard отклонил переход.');
    });
});

it('prefers the legal gate failure reason when legal and QA gates fail together', function (): void {
    $school = contentPipelineSchool();
    contentPipelineConfigureProviders(school: $school);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        $source = KbSource::factory()->create([
            'source_type' => KbSourceType::ModernTextbook->value,
            'legal_status' => KbLegalStatus::LegalReviewPending->value,
        ]);
        $entry = KbEntry::factory()->create([
            'source_id' => $source->id,
            'scope_type' => 'org_schools',
            'scope_id' => $school->id,
        ]);
        $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id]);
        $module = CntModule::factory()->create([
            'course_id' => $course->id,
            'status' => ContentModuleStatus::QaPending->value,
            'age_rating' => '6+',
            'age_rating_basis' => 'basis',
        ]);

        try {
            app(PublishModule::class)->execute(moduleId: $module->id);
        } catch (LogicException) {
            // expected
        }

        expect(app(ModulePublicationContext::class)->report->blockingGuard)->toBe('legal');
    });
});

it('audits platform-scope entitlement n/a outcomes', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $entry = KbEntry::factory()->create(['scope_type' => null, 'scope_id' => null]);
        $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id]);
        $module = CntModule::factory()->create([
            'course_id' => $course->id,
            'status' => ContentModuleStatus::QaPending->value,
            'age_rating' => '6+',
            'age_rating_basis' => 'basis',
        ]);
        attachApprovedQaReview(module: $module);

        app(PublishModule::class)->execute(moduleId: $module->id);
    });

    expect(collect($this->auditWrites)->contains(fn (AuditRecord $record): bool => $record->action === 'content.module.publication.entitlement_na'))
        ->toBeTrue();
});
