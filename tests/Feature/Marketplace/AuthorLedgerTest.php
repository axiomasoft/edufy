<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Domain\Market\Actions\RefundPurchase;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktPurchase;
use Platform\Contracts\TenantContext;

require_once __DIR__.'/../Billing/Ledger/support.php';
require_once __DIR__.'/../Billing/Payments/support.php';
require_once __DIR__.'/market-helpers.php';

beforeEach(function (): void {
    app(TenantContext::class)->runPlatform(function (): void {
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

    app(TenantContext::class)->runPlatform(fn () => app(RefundPurchase::class)->execute(purchaseId: $purchase->id));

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
