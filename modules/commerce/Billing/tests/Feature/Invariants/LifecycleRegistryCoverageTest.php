<?php

declare(strict_types=1);

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Billing\Application\Ports\Platform\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Domain\Detectors\UncoveredPersonalDataDetector;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants D53 lifecycle registry', function (): void {
    it('covers every Billing personal-data model with retention and erasure handlers', function (): void {
        $registry = app(DataLifecycleRegistry::class);
        $models = [
            CreditAccount::class,
            Invoice::class,
            Payment::class,
        ];

        foreach ($models as $model) {
            expect($registry->policyFor(model: $model)->model())->toBe($model)
                ->and($registry->erasureFor(model: $model))->toBeInstanceOf(ErasureHandler::class);
        }

        expect(billingRunDetector(fn () => app(UncoveredPersonalDataDetector::class)->models(models: $models)))->toBe([]);
    });

    it('covers the append-only credit entry carrier with a named retain basis', function (): void {
        $registry = app(DataLifecycleRegistry::class);

        expect($registry->policyFor(model: CreditEntry::class)->model())->toBe(CreditEntry::class)
            ->and($registry->erasureFor(model: CreditEntry::class))->toBeInstanceOf(ErasureHandler::class)
            ->and($registry->policyFor(model: CreditEntry::class)->mechanism())->toBe('retain')
            ->and(implode(' ', $registry->policyFor(model: CreditEntry::class)->guards()))->toContain('DP-08')
            ->and(implode(' ', $registry->policyFor(model: CreditEntry::class)->guards()))->not->toContain('ст. 29');
    });

    it('names the P0.13 gap for payer carriers instead of an invented statute', function (): void {
        $registry = app(DataLifecycleRegistry::class);

        foreach ([CreditAccount::class, Invoice::class, Payment::class] as $model) {
            $basis = implode(' ', $registry->policyFor(model: $model)->guards());

            expect($basis)->toContain('P0.13')
                ->and($basis)->not->toContain('402-ФЗ')
                ->and($basis)->not->toContain('ст. 29');
        }
    });
});
