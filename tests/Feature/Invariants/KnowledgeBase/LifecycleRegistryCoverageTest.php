<?php

declare(strict_types=1);

use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Infrastructure\Lifecycle\KbPretrainingCompletionRetentionPolicy;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Domain\Detectors\UncoveredPersonalDataDetector;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('KnowledgeBaseInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('KnowledgeBaseInvariants D53 kb lifecycle registry', function (): void {
    it('covers every kb personal-data model with retention and erasure handlers', function (): void {
        $registry = app(DataLifecycleRegistry::class);
        $models = [KbPretrainingCompletion::class, KbEntry::class, KbSource::class];

        foreach ($models as $model) {
            expect($registry->policyFor(model: $model)->model())->toBe($model)
                ->and($registry->erasureFor(model: $model))->toBeInstanceOf(ErasureHandler::class);
        }

        expect(kbRunDetector(fn () => app(UncoveredPersonalDataDetector::class)->models(models: $models)))->toBe([]);
    });

    it('uses retain mechanism for kb entries and sources', function (): void {
        $registry = app(DataLifecycleRegistry::class);
        expect($registry->policyFor(model: KbEntry::class)->mechanism())->toBe('retain')
            ->and($registry->policyFor(model: KbSource::class)->mechanism())->toBe('retain');
    });

    it('uses delete retention for kb pretraining completions', function (): void {
        expect(app(KbPretrainingCompletionRetentionPolicy::class)->mechanism())->toBe('delete')
            ->and(app(KbPretrainingCompletionRetentionPolicy::class)->settingKey())->toBe('privacy.kb_pretraining_retention_days');
    });
});
