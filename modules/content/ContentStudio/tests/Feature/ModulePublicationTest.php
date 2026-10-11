<?php

declare(strict_types=1);

use ContentStudio\Application\Content\Publication\PublishModule;
use ContentStudio\Contracts\LegalPublicationGate;
use ContentStudio\Contracts\LegalPublicationVerdict;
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
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support/PublicationSupport.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    seedContentPipeline();
    app()->instance(AuditPort::class, new class implements AuditPort
    {
        public function write(AuditRecord $record): AuditKey
        {
            return new AuditKey(id: 1, createdAt: new DateTimeImmutable);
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
    $this->school = contentPipelineSchool();
    $this->module = contentPipelineModule(school: $this->school);
    contentPipelineConfigureProviders(school: $this->school);
    gateSchoolAccount(school: $this->school, balance: '500.0000');
    grantPublicationEntitlement(school: $this->school);
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('rejects publication when the P11.3 legal gate is not cleared', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
        $source = KbSource::factory()->create([
            'source_type' => KbSourceType::SovietTextbook->value,
            'legal_status' => KbLegalStatus::LegalReviewPending->value,
        ]);
        $entry = KbEntry::factory()->create([
            'source_id' => $source->id,
            'scope_type' => 'org_schools',
            'scope_id' => $this->school->id,
        ]);
        $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id]);
        $module = CntModule::factory()->create([
            'course_id' => $course->id,
            'status' => ContentModuleStatus::QaPending->value,
            'age_rating' => '6+',
            'age_rating_basis' => 'basis',
        ]);
        attachApprovedQaReview(module: $module);

        expect(fn () => app(PublishModule::class)->execute(moduleId: $module->id))
            ->toThrow(LogicException::class, 'Guard отклонил переход.');

        expect(app(LegalPublicationGate::class)->isCleared($entry->id)->cleared)->toBeFalse();
    });
});

it('rejects publication without an approved QA review via the application guard', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
        $module = walkContentModuleToQaPending(school: $this->school, module: $this->module);
        classifyModuleForPublication(module: $module, actor: User::factory()->create());

        expect(fn () => app(PublishModule::class)->execute(moduleId: $module->id))
            ->toThrow(LogicException::class, 'Guard отклонил переход.');
    });
});

it('rejects publication without age classification on guard and database check', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
        $module = walkContentModuleToQaPending(school: $this->school, module: $this->module);
        attachApprovedQaReview(module: $module);

        expect(fn () => app(PublishModule::class)->execute(moduleId: $module->id))
            ->toThrow(LogicException::class, 'Guard отклонил переход.');

        expect(fn () => DB::table('cnt_modules')->where('id', $module->id)->update([
            'status' => ContentModuleStatus::Published->value,
            'production_manifest' => minimalProductionManifestPayload(),
        ]))->toThrow(LogicException::class);
    });
});

it('captures the manifest in the same transaction as publication', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
        $module = walkContentModuleToQaPending(school: $this->school, module: $this->module);
        attachApprovedQaReview(module: $module);
        classifyModuleForPublication(module: $module, actor: User::factory()->create());

        $report = app(PublishModule::class)->execute(moduleId: $module->id);

        $fresh = $module->fresh();
        expect($fresh->status)->toBe(ContentModuleStatus::Published)
            ->and($fresh->production_manifest)->toBeArray()
            ->and($report->manifestCapturedAt)->not->toBeNull()
            ->and($report->legalOutcome)->toBe('cleared')
            ->and($report->qaOutcome)->toBe('cleared')
            ->and($report->ageOutcome)->toBe('cleared');
    });
});

it('rolls back publication when the transaction fails before commit', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
        $module = walkContentModuleToQaPending(school: $this->school, module: $this->module);
        attachApprovedQaReview(module: $module);
        classifyModuleForPublication(module: $module, actor: User::factory()->create());

        expect(fn () => DB::transaction(function () use ($module): void {
            app(PublishModule::class)->execute(moduleId: $module->id);
            throw new RuntimeException('rollback');
        }))->toThrow(RuntimeException::class);

        $fresh = $module->fresh();
        expect($fresh->status)->toBe(ContentModuleStatus::QaPending)
            ->and($fresh->production_manifest)->toBeNull();
    });
});

it('blocks rewriting the manifest after publication', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
        $module = walkContentModuleToQaPending(school: $this->school, module: $this->module);
        attachApprovedQaReview(module: $module);
        classifyModuleForPublication(module: $module, actor: User::factory()->create());
        app(PublishModule::class)->execute(moduleId: $module->id);

        expect(fn () => $module->fresh()->update(['production_manifest' => minimalProductionManifestPayload()]))
            ->toThrow(LogicException::class);

        expect(fn () => DB::table('cnt_modules')->where('id', $module->id)->update([
            'production_manifest' => json_encode(minimalProductionManifestPayload()),
        ]))->toThrow(LogicException::class);
    });
});

it('blocks direct status updates outside the module publish edge', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
        $module = walkContentModuleToQaPending(school: $this->school, module: $this->module);

        expect(fn () => DB::table('cnt_modules')->where('id', $module->id)->update([
            'status' => ContentModuleStatus::Published->value,
        ]))->toThrow(LogicException::class, 'Прямой UPDATE status вне именованного ребра запрещён.');
    });
});

it('uses the injected LegalPublicationGate implementation rather than a local copy', function (): void {
    $calls = 0;
    app()->instance(LegalPublicationGate::class, new class($calls) implements LegalPublicationGate
    {
        public function __construct(private int &$calls) {}

        public function isCleared(string $kbEntryId): LegalPublicationVerdict
        {
            $this->calls++;

            return LegalPublicationVerdict::blocked(reason: 'stub_legal');
        }
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
        $module = walkContentModuleToQaPending(school: $this->school, module: $this->module);
        attachApprovedQaReview(module: $module);
        classifyModuleForPublication(module: $module, actor: User::factory()->create());

        expect(fn () => app(PublishModule::class)->execute(moduleId: $module->id))
            ->toThrow(LogicException::class);
    });

    expect($calls)->toBeGreaterThan(0);
});

it('reports detector queries as zero for published modules', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
        $module = walkContentModuleToQaPending(school: $this->school, module: $this->module);
        attachApprovedQaReview(module: $module);
        classifyModuleForPublication(module: $module, actor: User::factory()->create());
        app(PublishModule::class)->execute(moduleId: $module->id);
    });

    $qaViolations = DB::selectOne("SELECT count(*) AS c FROM cnt_modules m LEFT JOIN cnt_qa_reviews r ON r.module_id = m.id WHERE m.status='published' AND (r.id IS NULL OR r.verdict <> 'approved')");
    $publicationViolations = DB::selectOne("SELECT count(*) AS c FROM cnt_modules WHERE status='published' AND (age_rating IS NULL OR age_rating_basis IS NULL OR production_manifest IS NULL)");

    expect((int) $qaViolations->c)->toBe(0)
        ->and((int) $publicationViolations->c)->toBe(0);
});
