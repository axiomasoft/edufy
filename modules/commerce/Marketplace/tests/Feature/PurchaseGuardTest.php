<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use LogicException;
use Marketplace\Domain\Market\Actions\ConfirmPurchasePayment;
use Marketplace\Domain\Market\Actions\PurchaseListing;
use Marketplace\Domain\Market\Actions\WithdrawListing;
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

it('rejects purchase when buyer is a minor (AC-4 policy)', function (): void {
    [, , , $listing] = marketPurchaseFixture();
    $minorParent = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $minorParent->id, studentId: $student->id);

    expect(fn () => app(PurchaseListing::class)->execute(
        listingId: $listing->id,
        buyerId: $minorParent->id,
        studentId: $student->id,
    ))->toThrow(LogicException::class, 'Policy отклонила создание.');
});

it('rejects unrelated adult buyer without parent link (F-84)', function (): void {
    [, , , $listing] = marketPurchaseFixture();
    $stranger = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);

    expect(fn () => app(PurchaseListing::class)->execute(
        listingId: $listing->id,
        buyerId: $stranger->id,
        studentId: $student->id,
    ))->toThrow(LogicException::class, 'Guard отклонил создание.');
});

it('allows adult student self-purchase', function (): void {
    [, , , $listing] = marketPurchaseFixture();
    $adultStudent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);

    $purchaseId = app(PurchaseListing::class)->execute(
        listingId: $listing->id,
        buyerId: $adultStudent->id,
        studentId: $adultStudent->id,
    );

    expect(MktPurchase::query()->findOrFail($purchaseId)->status)->toBe(MktPurchaseStatus::Pending);
});

it('rejects purchase when adult threshold is not configured (fail-closed)', function (): void {
    [, , , $listing] = marketPurchaseFixture();
    marketClearAdultThreshold();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);

    expect(fn () => app(PurchaseListing::class)->execute(
        listingId: $listing->id,
        buyerId: $parent->id,
        studentId: $student->id,
    ))->toThrow(LogicException::class, 'Policy отклонила создание.');
});

it('keeps paid purchases when listing is withdrawn (AC-6)', function (): void {
    [$author, , , $listing] = marketPurchaseFixture();
    $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);

    $purchase = marketPaidPurchase(
        listingId: $listing->id,
        buyerId: $parent->id,
        studentId: $student->id,
    );

    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(WithdrawListing::class)->handle(
        listingId: $listing->id,
        actorId: $author->id,
    ));

    $purchase->refresh();
    expect($purchase->status)->toBe(MktPurchaseStatus::Paid);
});

// Negative ritual (b): disabling parent-link enforcement must fail F-84 — restore PurchaseGuard::buyerLinkedToStudent before merge.

it('INV98 rejects purchase when the buyer birth date is unknown', function (): void {
    [, , , $listing] = marketPurchaseFixture();
    $parent = User::factory()->create(['birth_date' => null]);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);

    expect(fn () => marketStartPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id))->toThrow(LogicException::class);
    expect(MktPurchase::query()->where('buyer_id', $parent->id)->exists())->toBeFalse();
});

it('INV98 rechecks buyer adulthood at payment after a birth date correction', function (?string $correctedBirthDate): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-27 12:00:00', 'UTC'));
    [, , , $listing] = marketPurchaseFixture();
    $parent = User::factory()->create(['birth_date' => '2001-09-27']);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    $purchaseId = marketStartPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);
    $purchase = MktPurchase::query()->findOrFail($purchaseId);
    expect($purchase->payment_id)->not->toBeNull();
    $parent->update(['birth_date' => $correctedBirthDate]);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($purchase): void {
        expect(fn () => app(ConfirmPurchasePayment::class)->handleByPaymentId(paymentId: (string) $purchase->payment_id))->toThrow(LogicException::class);
        expect($purchase->refresh()->status)->toBe(MktPurchaseStatus::Pending)
            ->and($purchase->paid_at)->toBeNull()
            ->and(MktAuthorLedgerEntry::query()->where('purchase_id', $purchase->id)->exists())->toBeFalse();
    });
})->with(['unknown date at payment' => [null], 'one day before eighteenth birthday' => ['2008-09-28']]);

it('INV98 records payment on the buyers eighteenth birthday using payment time', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-27 12:00:00', 'UTC'));
    [, , , $listing] = marketPurchaseFixture();
    $parent = User::factory()->create(['birth_date' => '2001-09-27']);
    $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
    marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
    $purchaseId = marketStartPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);
    $purchase = MktPurchase::query()->findOrFail($purchaseId);
    $parent->update(['birth_date' => '2008-09-28']);
    $paidAt = CarbonImmutable::parse('2026-09-28 12:00:00', 'UTC');
    $this->travelTo($paidAt);

    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(ConfirmPurchasePayment::class)->handleByPaymentId(paymentId: (string) $purchase->payment_id));

    expect($purchase->refresh()->status)->toBe(MktPurchaseStatus::Paid)
        ->and($purchase->paid_at?->toAtomString())->toBe($paidAt->toAtomString());
});
