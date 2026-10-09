<?php

declare(strict_types=1);

use Billing\Infrastructure\Detectors\EquationCWaiverDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants equation C waiver H-2', function (): void {
    it('records the named absence of third accounting instead of a green no-op', function (): void {
        expect(Schema::hasTable('feature_usages'))->toBeFalse()
            ->and(billingRunDetector(fn () => app(EquationCWaiverDetector::class)->deviationIds()))
            ->toBe(['H-2:equation_c_waived']);
    });
});
