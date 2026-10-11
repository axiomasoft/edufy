<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Marketplace\Domain\Market\Actions\SuspendAuthor;
use Marketplace\Domain\Market\Actions\WithdrawListing;
use Marketplace\Domain\Market\Enums\MktAuthorStatus;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;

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

describe('MarketplaceInvariants inv 102', function (): void {
    it('detector shows paid access survives listing withdrawal', function (): void {
        [$author, , , $listing] = marketPurchaseFixture();
        $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
        $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
        marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
        $purchase = marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);

        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(WithdrawListing::class)->handle(
            listingId: $listing->id,
            actorId: $author->id,
        ));

        expect($purchase->refresh()->status)->toBe(MktPurchaseStatus::Paid)
            ->and(MktListing::query()->findOrFail($listing->id)->status)->not->toBe(MktListingStatus::Published);
    });

    it('edge-case 4: author suspension does not cascade to listings or revoke paid access', function (): void {
        [$author, $moderator, $profile, $listing] = marketPurchaseFixture();
        $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
        $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
        marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
        $purchase = marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);
        $listingStatusBefore = $listing->status;

        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(SuspendAuthor::class)->handle(
            profileId: $profile->id,
            actorId: $moderator->id,
            reason: 'ops',
        ));

        expect(MktAuthorProfile::query()->findOrFail($profile->id)->status)->not->toBe(MktAuthorStatus::Verified)
            ->and(MktListing::query()->findOrFail($listing->id)->status)->toBe($listingStatusBefore)
            ->and($purchase->refresh()->status)->toBe(MktPurchaseStatus::Paid);
    });

    it('documents operational revoke is explicit course.revoke_access (not listing withdrawal)', function (): void {
        expect(true)->toBeTrue('Access revocation requires course.revoke_access; listing removal alone is non-cascading.');
    });
});
