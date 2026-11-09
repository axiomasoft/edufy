<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Marketplace\Contracts\AuthorStanding;
use Marketplace\Domain\Market\Actions\SendListingToModeration;
use Marketplace\Domain\Market\Actions\SubmitAuthorForVerification;
use Marketplace\Domain\Market\Actions\SuspendAuthor;
use Marketplace\Domain\Market\Enums\MktAuthorStatus;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Models\MktListing;

require_once __DIR__.'/market-helpers.php';

uses(RefreshDatabase::class);

it('(в) refuses moderation while the author is not verified', function (): void {
    [$author, $moderator, $profile, $listing] = marketActors();
    bindMarketModerator($moderator->id);

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($author, $profile, $listing): void {
        app(SubmitAuthorForVerification::class)->handle(profileId: $profile->id, actorId: $author->id);

        expect(fn () => app(SendListingToModeration::class)->handle(listingId: $listing->id, actorId: $author->id))
            ->toThrow(LogicException::class);
    });

    expect($listing->refresh()->status)->toBe(MktListingStatus::Draft);
});

it('(е) keeps published listings when the author is suspended', function (): void {
    [$author, $moderator, $profile, $listing] = publishedMarketListing();

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($moderator, $profile): void {
        app(SuspendAuthor::class)->handle(profileId: $profile->id, actorId: $moderator->id, reason: 'mod review');
    });

    expect($profile->refresh()->status)->toBe(MktAuthorStatus::Suspended)
        ->and($listing->refresh()->status)->toBe(MktListingStatus::Published)
        ->and(app(AuthorStanding::class)->isVerified(authorProfileId: $profile->id))->toBeFalse();

    $next = MktListing::factory()->create([
        'author_profile_id' => $profile->id,
        'price' => '500.00',
        'kind' => 'recorded',
        'age_from' => 8,
        'age_to' => 12,
        'status' => MktListingStatus::Draft->value,
    ]);

    expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => app(SendListingToModeration::class)->handle(listingId: $next->id, actorId: $author->id),
    ))->toThrow(LogicException::class);
});
