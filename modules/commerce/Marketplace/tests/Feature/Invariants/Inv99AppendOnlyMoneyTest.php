<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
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

describe('MarketplaceInvariants inv 99', function (): void {
    it('detector finds zero duplicate sale_income rows', function (): void {
        [, , , $listing] = marketPurchaseFixture();
        $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
        $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
        marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
        marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);

        expect(MarketplaceInvariantDetectors::duplicateSaleIncomePurchaseIds())->toBe([]);
    });

    it('negative ritual: ledger update is rejected at the database layer', function (): void {
        [, , , $listing] = marketPurchaseFixture();
        $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
        $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
        marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
        $purchase = marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);

        $entryId = (string) MktAuthorLedgerEntry::query()
            ->where('purchase_id', $purchase->id)
            ->where('entry_type', MktLedgerEntryType::SaleIncome->value)
            ->value('id');

        expect(fn () => DB::update('UPDATE mkt_author_ledger SET delta = ? WHERE id = ?', ['1.00', $entryId]))
            ->toThrow(QueryException::class);
    });
});
