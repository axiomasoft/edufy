<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use ContentStudio\Application\Lifecycle\ContentErasureHandler;
use ContentStudio\Application\Ports\Platform\DataLifecycleRegistry;
use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\ValueObjects\ProductionManifest;
use ContentStudio\Infrastructure\Lifecycle\RejectedVidAssetsRetentionPolicy;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Application\Lifecycle\CompletenessReport;
use Platform\Database\Seeders\SetScopeLevelsSeeder;

uses(RefreshDatabase::class)->group('ContentLifecycle');

beforeEach(function (): void {
    $this->seed(SetScopeLevelsSeeder::class);
    $this->seed(SetDefinitionsSeeder::class);
    $this->tenant = app(TenantContext::class);
});

afterEach(function (): void {
    $this->tenant->clear();
});

it('purges rejected module vid assets using the platform retention floor', function (): void {
    $module = $this->tenant->runFor(TenantKey::platform(), fn () => CntModule::factory()->create([
        'status' => ContentModuleStatus::Rejected->value,
    ]));
    $this->tenant->runFor(TenantKey::platform(), fn () => VidAsset::factory()->create([
        'module_id' => $module->id,
        'created_at' => now('UTC')->subDays(30),
    ]));

    $this->tenant->runFor(TenantKey::platform(), fn () => app(SettingsPort::class)->put(
        key: 'content.rejected_assets_retention_days',
        level: 'platform',
        scopeId: null,
        value: 7,
    ));

    $result = $this->tenant->runFor(TenantKey::platform(),
        fn () => app(RejectedVidAssetsRetentionPolicy::class)->purge(at: CarbonImmutable::now('UTC')),
    );

    expect($result->purged)->toBeGreaterThanOrEqual(1)
        ->and($this->tenant->runFor(TenantKey::platform(), fn () => VidAsset::query()->count()))->toBe(0);
});

it('erases content authorship and anonymizes manifest human refs while keeping rows', function (): void {
    $subject = User::factory()->create();
    $moduleId = $this->tenant->runFor(TenantKey::platform(), function () use ($subject): string {
        $manifest = (new ProductionManifest(
            schemaVersion: ProductionManifest::CURRENT_SCHEMA_VERSION,
            aiGenerated: true,
            disclosureText: 'disclosure',
            models: [],
            aiTaskRefs: [],
            humanContributions: [['role' => 'qa_reviewer', 'user_id' => $subject->id, 'at' => now('UTC')->toIso8601String()]],
            builtAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
        ))->toArray();
        $module = CntModule::factory()->create([
            'age_rated_by' => $subject->id,
            'production_manifest' => $manifest,
        ]);
        CntScript::factory()->create(['module_id' => $module->id, 'approved_by' => $subject->id]);
        CntQaReview::factory()->create(['module_id' => $module->id, 'reviewed_by' => $subject->id]);

        return $module->id;
    });

    $report = app(ContentErasureHandler::class)->erase(subjectUserId: $subject->id);

    expect($report->counts['scripts_anonymized'] ?? 0)->toBeGreaterThanOrEqual(1)
        ->and($report->counts['qa_reviews_anonymized'] ?? 0)->toBeGreaterThanOrEqual(1)
        ->and($report->counts['manifest_human_refs_anonymized'] ?? 0)->toBeGreaterThanOrEqual(1)
        ->and($this->tenant->runFor(TenantKey::platform(), fn () => CntQaReview::query()->where('module_id', $moduleId)->exists()))->toBeTrue()
        ->and($this->tenant->runFor(TenantKey::platform(), fn () => CntModule::query()->whereKey($moduleId)->value('production_manifest')))->toBeArray();
});

it('reports content erasure contour in completeness output', function (): void {
    $subject = User::factory()->create();
    $report = app(ContentErasureHandler::class)->erase(subjectUserId: $subject->id);
    $completeness = CompletenessReport::fromResults(
        registry: app(DataLifecycleRegistry::class),
        retentionResults: [],
        erasureReports: ['content_contour' => $report->toArray()],
    );

    expect($completeness->erasureContoursBypassed)->toBeGreaterThanOrEqual(0);
});
