<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktPurchase;

require_once dirname(__DIR__, 5).'/modules/commerce/Billing/tests/Feature/Ledger/support.php';
require_once dirname(__DIR__, 5).'/modules/commerce/Billing/tests/Feature/Payments/support.php';
require_once __DIR__.'/market-helpers.php';

beforeEach(function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        seedBillingLedger();
        paymentsSetPaymentDriver(driver: 'fake');
        marketEnsureAdultThreshold();
        marketSeedCommissionSchedule();
    });
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
    paymentsSetPaymentDriver(driver: null);
});

/*
 * SC-MARKET-002 (commerce side). A school transfer is executed by school/Contingent in another service; paid
 * marketplace access survives it because (1) commerce's only school operation is listing prescreening and it
 * consumes no school events, so no transfer fact reaches mkt_* rows, (2) purchases carry no school scope,
 * (3) the paid row and its single sale_income stay intact.
 * The cross-service end-to-end walk (real TransferProcess + commerce) belongs to the D-wave scenario suite.
 */
it('SC-MARKET-002 keeps paid marketplace access independent of school transfers', function (): void {
    $consumes = json_decode((string) file_get_contents(dirname(__DIR__, 5).'/apps/commerce/service.json'), true, flags: JSON_THROW_ON_ERROR)['consumes'];
    $schoolHttp = array_values(array_filter($consumes['http'], fn (string $contract): bool => str_starts_with($contract, 'school.')));
    $schoolEvents = array_values(array_filter($consumes['events'], fn (string $contract): bool => str_starts_with($contract, 'school.')));
    expect($schoolHttp)->toBe(['school.prescreen_port.start'])
        ->and($schoolEvents)->toBe([])
        ->and(Schema::hasColumn('mkt_purchases', 'school_id'))->toBeFalse();

    $student = marketUser(['birth_date' => marketMinorBirthDate()]);
    $parent = marketUser(['birth_date' => marketAdultBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    [, , , $listing] = marketPurchaseFixture();
    $purchase = marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);
    $before = $purchase->getRawOriginal();

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($before, $purchase, $student): void {
        $fresh = MktPurchase::query()->findOrFail($purchase->id);

        expect($fresh->status)->toBe(MktPurchaseStatus::Paid)
            ->and($fresh->student_id)->toBe($student->id)
            ->and($fresh->getRawOriginal())->toBe($before)
            ->and(MktAuthorLedgerEntry::query()
                ->where('purchase_id', $purchase->id)
                ->where('entry_type', MktLedgerEntryType::SaleIncome->value)
                ->count())->toBe(1);
    });
});
