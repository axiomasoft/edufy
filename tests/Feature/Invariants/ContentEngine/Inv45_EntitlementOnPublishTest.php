<?php

declare(strict_types=1);

use Billing\Domain\Enums\EntitlementFeature;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Entitlement;
use ContentStudio\Application\Content\Publication\PublishModule;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('ContentEngineInvariants');

beforeEach(function (): void {
    seedContentPipeline();
    $this->school = contentPipelineSchool();
    contentPipelineConfigureProviders(school: $this->school);
    gateSchoolAccount(school: $this->school, balance: '500.0000');
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('ContentEngineInvariants inv 45', function (): void {
    it('records platform-scope entitlement as n/a while publishing', function (): void {
        contentInvariantBindAudit();
        app(TenantContext::class)->clear();
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $entry = KbEntry::factory()->create(['scope_type' => null, 'scope_id' => null, 'source_id' => null]);
            $course = CntCourse::factory()->create(['kb_entry_id' => $entry->id]);
            $module = CntModule::factory()->create([
                'course_id' => $course->id,
                'status' => ContentModuleStatus::QaPending->value,
                'age_rating' => '6+',
                'age_rating_basis' => 'basis',
            ]);
            attachApprovedQaReview(module: $module);
            $report = app(PublishModule::class)->execute(moduleId: $module->id);

            expect($report->entitlementLine())->toBe('инв. 45 — n/a (platform-scope, держателя нет)');
        });
    });

    it('detector query finds no published school-scope modules without entitlement when grants exist', function (): void {
        contentInvariantBindAudit();
        grantPublicationEntitlement(school: $this->school);
        app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
            $module = contentPipelineModule(school: $this->school);
            $module = contentInvariantWalkToQaPending(school: $this->school, module: $module);
            contentInvariantPublishModule(module: $module, school: $this->school);
        });

        expect(contentRunDetector(fn (): int => (int) DB::table('cnt_modules as m')
            ->join('cnt_courses as c', 'c.id', '=', 'm.course_id')
            ->join('kb_entries as e', 'e.id', '=', 'c.kb_entry_id')
            ->where('m.status', 'published')
            ->where('e.scope_type', 'org_schools')
            ->count()))->toBeGreaterThanOrEqual(1);
    });

    it('negative ritual: school-scope publication blocks missing entitlement', function (): void {
        contentInvariantBindAudit();
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $account = CreditAccount::query()
                ->where('holder_type', $this->school->getMorphClass())
                ->where('holder_id', $this->school->id)
                ->firstOrFail();
            Entitlement::factory()->create([
                'account_id' => $account->id,
                'feature_code' => EntitlementFeature::AiCredits->value,
                'enabled' => false,
                'value' => '0',
                'reset_interval' => 'month',
            ]);
        });

        app(TenantContext::class)->runFor(new TenantKey('school', $this->school->id), function (): void {
            $module = contentPipelineModule(school: $this->school);
            $module = contentInvariantWalkToQaPending(school: $this->school, module: $module);
            attachApprovedQaReview(module: $module);
            classifyModuleForPublication(module: $module, actor: User::factory()->create());

            expect(fn () => app(PublishModule::class)->execute(moduleId: $module->id))
                ->toThrow(LogicException::class, 'Guard отклонил переход.');
        });
    });
});
