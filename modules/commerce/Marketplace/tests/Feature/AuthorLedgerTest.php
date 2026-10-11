<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Domain\Market\Actions\RefundPurchase;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Services\CommissionResolver;

require_once dirname(__DIR__, 5).'/modules/commerce/Billing/tests/Feature/Ledger/support.php';
require_once dirname(__DIR__, 5).'/modules/commerce/Billing/tests/Feature/Payments/support.php';
require_once __DIR__.'/market-helpers.php';

beforeEach(function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        seedBillingLedger();
        paymentsSetPaymentDriver(driver: 'fake');
        config(['billing.webhook.backoff_base_seconds' => 0]);
        marketEnsureAdultThreshold();
        marketSeedCommissionSchedule();
    });
});

it('does not duplicate sale_income on repeated payment webhook (AC-5)', function (): void {
    [, , , $listing] = marketPurchaseFixture();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);

    $externalId = (string) Str::uuid7();
    $purchaseId = marketStartPurchase(
        listingId: $listing->id,
        buyerId: $parent->id,
        studentId: $student->id,
        externalId: $externalId,
    );

    marketConfirmPurchaseWebhook(externalPaymentId: $externalId, eventId: 'evt_market_once');
    marketConfirmPurchaseWebhook(externalPaymentId: $externalId, eventId: 'evt_market_twice');

    $purchase = MktPurchase::query()->findOrFail($purchaseId);
    expect($purchase->status)->toBe(MktPurchaseStatus::Paid)
        ->and(MktAuthorLedgerEntry::query()->where('purchase_id', $purchaseId)->where('entry_type', MktLedgerEntryType::SaleIncome->value)->count())->toBe(1);
});

it('records refund_reversal without mutating prior ledger rows (AC-5e)', function (): void {
    [$author, , $profile, $listing] = marketPurchaseFixture();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);

    $purchase = marketPaidPurchase(
        listingId: $listing->id,
        buyerId: $parent->id,
        studentId: $student->id,
    );

    $before = MktAuthorLedgerEntry::query()->orderBy('created_at')->get();
    $checksum = md5(json_encode($before->map(fn ($row) => [$row->id, $row->delta, $row->balance_after])->all(), JSON_THROW_ON_ERROR));

    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(RefundPurchase::class)->execute(purchaseId: $purchase->id));

    $after = MktAuthorLedgerEntry::query()->orderBy('created_at')->get();
    expect($after->count())->toBe($before->count() + 1)
        ->and(md5(json_encode($before->map(fn ($row) => [$row->id, $row->delta, $row->balance_after])->all(), JSON_THROW_ON_ERROR)))->toBe($checksum)
        ->and($after->last()?->entry_type)->toBe(MktLedgerEntryType::RefundReversal)
        ->and($purchase->refresh()->status)->toBe(MktPurchaseStatus::Refunded);

    $firstId = (string) $before->first()?->id;
    expect(fn () => DB::update('UPDATE mkt_author_ledger SET delta = ? WHERE id = ?', ['1.00', $firstId]))
        ->toThrow(QueryException::class);
});

// Negative ritual (e): dropping mkt_author_ledger_append_only_trigger must fail refund_reversal append-only proof — restore trigger before merge.

it('INV99 snapshots commission at payment and preserves it after listing and schedule changes', function (): void {
    [, , , $listing] = marketPurchaseFixture();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    $externalId = (string) Str::uuid7();
    $purchaseId = marketStartPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id, externalId: $externalId);
    marketSeedCommissionSchedule(rate: '0.2500');
    app(CommissionResolver::class)->applyListingCommissionRate(listingId: $listing->id, commissionRate: '0.2500');
    $listing->update(['price' => '2000.00']);

    marketConfirmPurchaseWebhook(externalPaymentId: $externalId, eventId: 'inv99_payment');
    $purchase = MktPurchase::query()->findOrFail($purchaseId);
    expect($purchase->status)->toBe(MktPurchaseStatus::Paid)
        ->and($purchase->commission_rate)->toBe('0.2500')
        ->and($purchase->amount)->toBe('1500.00')
        ->and($purchase->commission_amount)->toBe('375.00')
        ->and($purchase->author_amount)->toBe('1125.00');
    $paidAmounts = [$purchase->commission_rate, $purchase->commission_amount, $purchase->author_amount];

    marketSeedCommissionSchedule(rate: '0.3500');
    app(CommissionResolver::class)->applyListingCommissionRate(listingId: $listing->id, commissionRate: '0.3500');
    marketConfirmPurchaseWebhook(externalPaymentId: $externalId, eventId: 'inv99_replayed_payment');
    $purchase->refresh();
    expect([$purchase->commission_rate, $purchase->commission_amount, $purchase->author_amount])->toBe($paidAmounts)
        ->and(MktAuthorLedgerEntry::query()->where('purchase_id', $purchaseId)->where('entry_type', MktLedgerEntryType::SaleIncome->value)->sole()->delta)->toBe($purchase->author_amount);
});

it('INV104 records the exact negative author amount in the purchase currency', function (): void {
    [, , , $listing] = marketPurchaseFixture();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    $purchase = marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);

    app(RefundPurchase::class)->execute(purchaseId: $purchase->id);
    $reversal = MktAuthorLedgerEntry::query()->where('purchase_id', $purchase->id)->where('entry_type', MktLedgerEntryType::RefundReversal->value)->sole();
    expect($purchase->refresh()->status)->toBe(MktPurchaseStatus::Refunded)
        ->and($reversal->purchase_id)->toBe($purchase->id)
        ->and($reversal->currency)->toBe($purchase->currency)
        ->and($reversal->delta)->toBe(bcsub('0', $purchase->author_amount, 2));
});

it('INV104 rolls purchase status and reversal back together when the ledger insert fails', function (): void {
    [, , , $listing] = marketPurchaseFixture();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    $purchase = marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);
    $before = MktAuthorLedgerEntry::query()->where('purchase_id', $purchase->id)->get()->map->getRawOriginal()->all();
    $dispatcher = MktAuthorLedgerEntry::getEventDispatcher();
    if ($dispatcher === null) {
        throw new LogicException('Ledger fixture requires the model event dispatcher.');
    }
    MktAuthorLedgerEntry::setEventDispatcher(clone $dispatcher);
    MktAuthorLedgerEntry::creating(function (MktAuthorLedgerEntry $entry): void {
        if ($entry->entry_type === MktLedgerEntryType::RefundReversal) {
            throw new RuntimeException('inv104 reversal insert failed');
        }
    });
    try {
        expect(fn () => app(RefundPurchase::class)->execute(purchaseId: $purchase->id))->toThrow(RuntimeException::class, 'inv104 reversal insert failed');
        expect($purchase->refresh()->status)->toBe(MktPurchaseStatus::Paid)
            ->and(MktAuthorLedgerEntry::query()->where('purchase_id', $purchase->id)->get()->map->getRawOriginal()->all())->toBe($before)
            ->and(MktAuthorLedgerEntry::query()->where('purchase_id', $purchase->id)->where('entry_type', MktLedgerEntryType::RefundReversal->value)->count())->toBe(0);
    } finally {
        MktAuthorLedgerEntry::setEventDispatcher($dispatcher);
    }
});
