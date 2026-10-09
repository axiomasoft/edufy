<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\CntStyleProfile;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use ContentStudio\Infrastructure\Lifecycle\RejectedVidAssetsRetentionPolicy;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Domain\Detectors\UncoveredPersonalDataDetector;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('ContentEngineInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('ContentEngineInvariants D53 content lifecycle registry', function (): void {
    it('covers every content personal-data model with retention and erasure handlers', function (): void {
        $registry = app(DataLifecycleRegistry::class);
        $models = [
            CntScript::class,
            VidStoryboard::class,
            CntQaReview::class,
            CntModule::class,
            CntStyleProfile::class,
        ];

        foreach ($models as $model) {
            expect($registry->policyFor(model: $model)->mechanism())->toBe('retain')
                ->and($registry->erasureFor(model: $model))->toBeInstanceOf(ErasureHandler::class);
        }

        expect($registry->policyFor(model: VidAsset::class)->mechanism())->toBe('delete')
            ->and(app(RejectedVidAssetsRetentionPolicy::class)->settingKey())->toBe('content.rejected_assets_retention_days');

        expect(contentRunDetector(fn () => app(UncoveredPersonalDataDetector::class)->models(models: $models)))->toBe([]);
    });

    it('uses retain mechanism for published human attribution carriers', function (): void {
        $registry = app(DataLifecycleRegistry::class);
        expect($registry->policyFor(model: CntQaReview::class)->mechanism())->toBe('retain')
            ->and($registry->policyFor(model: CntScript::class)->mechanism())->toBe('retain');
    });

    it('uses delete retention for rejected module vid assets', function (): void {
        expect(app(RejectedVidAssetsRetentionPolicy::class)->mechanism())->toBe('delete');
    });
});
