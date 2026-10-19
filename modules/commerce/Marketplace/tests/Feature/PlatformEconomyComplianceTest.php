<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Validation\ValidationException;
use Marketplace\Domain\Market\Actions\AcceptPartnerAgreement;
use Marketplace\Domain\Market\Services\CommissionResolver;
use Marketplace\Infrastructure\Market\MktPartnerAgreementStoreRepository;

require_once __DIR__.'/market-helpers.php';

beforeEach(function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => marketEnsureAdultThreshold());
});

it('rejects listing commission change without announced effective schedule (з)', function (): void {
    [, , , $listing] = marketPurchaseFixture();

    expect(fn () => app(CommissionResolver::class)->applyListingCommissionRate(
        listingId: $listing->id,
        commissionRate: '0.2500',
    ))->toThrow(ValidationException::class);
});

it('keeps superseded partner agreement readable after replacement (и)', function (): void {
    [, , $profile] = marketPurchaseFixture();
    $repo = app(MktPartnerAgreementStoreRepository::class);

    $first = $repo->insert(
        authorProfileId: $profile->id,
        version: 1,
        contentHash: hash('sha256', 'v1-body'),
        body: 'Partner offer v1',
        effectiveFrom: CarbonImmutable::now('UTC')->subYears(4),
        effectiveTo: CarbonImmutable::now('UTC')->subYears(3),
    );

    $second = $repo->insert(
        authorProfileId: $profile->id,
        version: 2,
        contentHash: hash('sha256', 'v2-body'),
        body: 'Partner offer v2',
        effectiveFrom: CarbonImmutable::now('UTC')->subYears(3),
    );

    app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(AcceptPartnerAgreement::class)->execute(
        agreementId: $second['id'],
        acceptedBy: $profile->user_id,
    ));

    $historical = $repo->findVersion(authorProfileId: $profile->id, version: 1);
    $current = $repo->findVersion(authorProfileId: $profile->id, version: 2);

    expect($historical)->not->toBeNull()
        ->and($historical['body'])->toBe('Partner offer v1')
        ->and($current)->not->toBeNull()
        ->and($current['accepted_at'])->not->toBeNull();
});

// Negative ritual (з): removing CommissionResolver::assertAnnouncedRate must fail scenario з — restore gate before merge.
