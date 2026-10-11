<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Marketplace\Domain\Live\Actions\StartLiveSession;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktPurchase;

require_once __DIR__.'/../live-helpers.php';

uses()->group('MarketplaceInvariants');

beforeEach(function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        marketEnsureAdultThreshold();
        marketSeedCommissionSchedule();
    });
    marketBindLiveConferenceProvider(configured: true);
});

describe('MarketplaceInvariants inv 101', function (): void {
    it('detector blocks live start without listing-scoped consent for a minor seat', function (): void {
        [, , , $listing] = marketLiveListingFixture();
        $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
        $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
        marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($listing, $parent, $student): void {
            MktPurchase::factory()->create([
                'listing_id' => $listing->id,
                'buyer_id' => $parent->id,
                'student_id' => $student->id,
                'status' => MktPurchaseStatus::Paid->value,
                'paid_at' => now('UTC'),
                'amount' => $listing->price,
                'commission_rate' => $listing->commission_rate ?? '0.1500',
            ]);
        });

        $session = marketScheduleLiveSession(listing: $listing);

        expect(fn () => app(StartLiveSession::class)->handle(sessionId: $session->id))
            ->toThrow(LogicException::class, 'Live participation consent is missing for a participant.');
    });

    it('allows live start after consent and recording requirement (negative ritual inverse)', function (): void {
        [, , , $listing] = marketLiveListingFixture();
        $parent = User::factory()->create(['birth_date' => marketAdultBirthDate()]);
        $student = User::factory()->create(['birth_date' => marketMinorBirthDate()]);
        marketLinkParentToStudent(parentId: $parent->id, studentId: $student->id);
        marketGrantLiveConsent(parentId: $parent->id, studentId: $student->id, listingId: $listing->id);
        marketPaidPurchase(listingId: $listing->id, buyerId: $parent->id, studentId: $student->id);

        $session = marketScheduleLiveSession(listing: $listing);

        app(StartLiveSession::class)->handle(sessionId: $session->id);

        expect($session->refresh()->status->value)->toBe('live');
    });
});
