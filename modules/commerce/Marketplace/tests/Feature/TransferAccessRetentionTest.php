<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\Schema;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\MarketplaceModuleManifest;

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
 * marketplace access survives it because (1) commerce consumes no school HTTP and no school events, so no
 * transfer fact reaches mkt_* rows, (2) purchases carry no school scope,
 * (3) the paid row and its single sale_income stay intact.
 * The cross-service end-to-end walk (real TransferProcess + commerce) belongs to the D-wave scenario suite.
 */
it('SC-MARKET-002 keeps paid marketplace access independent of school transfers', function (): void {
    $consumes = json_decode((string) file_get_contents(dirname(__DIR__, 5).'/apps/commerce/service.json'), true, flags: JSON_THROW_ON_ERROR)['consumes'];
    $transferHttp = array_values(array_filter($consumes['http'], fn (string $contract): bool => str_contains($contract, 'transfer')));
    $transferEvents = array_values(array_filter($consumes['events'], fn (string $contract): bool => str_contains($contract, 'transfer')));
    $marketplaceSrc = dirname(__DIR__, 2).'/src';
    $marketplaceSchoolCalls = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($marketplaceSrc, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $code = (string) file_get_contents($file->getPathname());
        if (preg_match('/["\'](?:school|contingent)\.[a-z0-9_.]+["\']/', $code, $match) === 1) {
            $marketplaceSchoolCalls[] = $file->getFilename().':'.$match[0];
        }
    }
    $marketplaceEvents = array_values(array_filter(
        (new MarketplaceModuleManifest)->eventConsumers(),
        fn (string $event): bool => str_starts_with($event, 'school.') || str_starts_with($event, 'contingent.'),
    ));
    expect($transferHttp)->toBe([])
        ->and($transferEvents)->toBe([])
        ->and($marketplaceSchoolCalls)->toBe([])
        ->and($marketplaceEvents)->toBe([])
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
