<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use LogicException;
use Marketplace\Domain\Market\Actions\PurchaseListing;
use Marketplace\Domain\Market\Actions\WithdrawListing;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktPurchase;
use Platform\Contracts\TenantContext;

require_once __DIR__.'/../Billing/Ledger/support.php';
require_once __DIR__.'/../Billing/Payments/support.php';
require_once __DIR__.'/market-helpers.php';

beforeEach(function (): void {
    app(TenantContext::class)->runPlatform(function (): void {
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

    app(TenantContext::class)->runPlatform(fn () => app(WithdrawListing::class)->handle(
        listingId: $listing->id,
        actorId: $author->id,
    ));

    $purchase->refresh();
    expect($purchase->status)->toBe(MktPurchaseStatus::Paid);
});

// Negative ritual (b): disabling parent-link enforcement must fail F-84 — restore PurchaseGuard::buyerLinkedToStudent before merge.
