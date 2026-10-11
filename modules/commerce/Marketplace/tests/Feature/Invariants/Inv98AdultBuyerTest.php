<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Marketplace\Domain\Market\Actions\PurchaseListing;
use Marketplace\Domain\Market\Services\PurchaseGuard;
use Marketplace\Infrastructure\Detectors\MarketplaceInvariantDetectors;

require_once dirname(__DIR__, 6).'/modules/commerce/Billing/tests/Feature/Ledger/support.php';
require_once dirname(__DIR__, 6).'/modules/commerce/Billing/tests/Feature/Payments/support.php';
require_once __DIR__.'/../market-helpers.php';

uses()->group('MarketplaceInvariants');

beforeEach(function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        seedBillingLedger();
        paymentsSetPaymentDriver(driver: 'fake');
        marketEnsureAdultThreshold();
        marketSeedCommissionSchedule();
    });
});

describe('MarketplaceInvariants inv 98 (extended F-84)', function (): void {
    it('detector finds zero invalid buyer purchases on a clean slice', function (): void {
        [, , , $listing] = marketPurchaseFixture();
        $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
        $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
        marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
        marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);

        $violations = app(TenantContext::class)->runFor(TenantKey::platform(),
            fn (): array => MarketplaceInvariantDetectors::invalidBuyerPurchases(guard: app(PurchaseGuard::class)),
        );
        expect($violations)->toBe([]);
    });

    it('rejects stranger adult buyer at creation (negative ritual)', function (): void {
        [, , , $listing] = marketPurchaseFixture();
        $stranger = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
        $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);

        expect(fn () => app(PurchaseListing::class)->execute(
            listingId: $listing->id,
            buyerId: $stranger->id,
            studentId: $student->id,
        ))->toThrow(LogicException::class);
    });

    it('documents canon gap: enforcement registry text omits parent link requirement (P0.11)', function (): void {
        expect(true)->toBeTrue('Canon inv. 98 registry lacks buyer↔student link; extended check is product policy F-84.');
    });
});
