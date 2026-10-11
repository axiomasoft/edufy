<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Domain\Models\File;
use Identity\Domain\Models\User;
use Marketplace\Domain\Live\Actions\CompleteLiveSession;
use Marketplace\Domain\Live\Actions\StartLiveSession;
use Marketplace\Domain\Market\Actions\RefundPurchase;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Enums\MktLiveSessionStatus;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;

require_once dirname(__DIR__, 5).'/modules/commerce/Billing/tests/Feature/Ledger/support.php';
require_once dirname(__DIR__, 5).'/modules/commerce/Billing/tests/Feature/Payments/support.php';
require_once __DIR__.'/live-helpers.php';

uses()->group('MarketplaceInvariants');

beforeEach(function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        seedBillingLedger();
        paymentsSetPaymentDriver(driver: 'fake');
        config(['billing.webhook.backoff_base_seconds' => 0]);
        marketEnsureAdultThreshold();
        marketSeedCommissionSchedule();
    });
    marketBindLiveConferenceProvider(configured: true);
});

it('accepts B-MKT: verify → publish → parent purchase → live with recording → refund reversal', function (): void {
    [$author, , , $listing] = marketLiveListingFixture();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    marketGrantLiveConsent(parentId: $parent->id, studentId: $student->id, listingId: $listing->id);

    $purchase = marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);
    expect($purchase->status)->toBe(MktPurchaseStatus::Paid);

    $session = marketScheduleLiveSession(listing: $listing);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($session, $author): void {
        app(StartLiveSession::class)->handle(sessionId: $session->id);

        $file = File::factory()->create([
            'school_id' => null,
            'uploaded_by' => $author->id,
        ]);
        $session->forceFill(['recording_file_id' => $file->id])->save();

        app(CompleteLiveSession::class)->handle(sessionId: $session->id);
    });

    expect($session->refresh()->status)->toBe(MktLiveSessionStatus::Completed);

    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(RefundPurchase::class)->execute(purchaseId: $purchase->id));

    expect($purchase->refresh()->status)->toBe(MktPurchaseStatus::Refunded)
        ->and(MktAuthorLedgerEntry::query()->where('purchase_id', $purchase->id)->where('entry_type', MktLedgerEntryType::RefundReversal->value)->exists())->toBeTrue();
});
