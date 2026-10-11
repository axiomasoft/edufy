<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Marketplace\Application\Ports\Identity\ConsentRequest;
use Marketplace\Application\Ports\Identity\ConsentScope;
use Marketplace\Application\Ports\Identity\ConsentService;
use Marketplace\Application\Ports\Identity\ConsentType;
use Marketplace\Contracts\LiveConferenceProvider;
use Marketplace\Domain\Live\Actions\ScheduleLiveSession;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktLiveSession;

require_once __DIR__.'/market-helpers.php';

function marketBindLiveConferenceProvider(bool $configured = true): void
{
    app()->instance(LiveConferenceProvider::class, new class($configured) implements LiveConferenceProvider
    {
        public function __construct(private bool $configured) {}

        public function isConfigured(): bool
        {
            return $this->configured;
        }
    });
}

/**
 * @return array{0: User, 1: User, 2: MktAuthorProfile, 3: MktListing}
 */
function marketLiveListingFixture(): array
{
    [$author, $moderator, $profile, $listing] = publishedMarketListing();
    $listing->update(['kind' => 'live', 'status' => MktListingStatus::Published->value]);

    return [$author, $moderator, $profile, $listing->refresh()];
}

function marketGrantLiveConsent(string $parentId, string $studentId, string $listingId): void
{
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($parentId, $studentId, $listingId): void {
        app(ConsentService::class)->grant(new ConsentRequest(
            actorId: $parentId,
            studentId: $studentId,
            type: ConsentType::MarketplaceLiveParticipation->value,
            scope: ConsentScope::Platform,
            schoolId: null,
            policyVersion: 'v1',
            evidenceHash: str_repeat('b', 64),
            scopeType: 'mkt_listings',
            scopeId: $listingId,
        ));
    });
}

function marketScheduleLiveSessionWithoutRecording(MktListing $listing): MktLiveSession
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($listing): MktLiveSession {
        $sessionId = app(ScheduleLiveSession::class)->handle(
            listingId: $listing->id,
            authorProfileId: $listing->author_profile_id,
            startsAt: CarbonImmutable::now('UTC')->addHour(),
            timezone: 'Europe/Moscow',
            recordingRequired: false,
        );

        return MktLiveSession::query()->findOrFail($sessionId);
    });
}

function marketScheduleLiveSession(MktListing $listing, ?CarbonImmutable $startsAt = null): MktLiveSession
{
    $startsAt ??= CarbonImmutable::now('UTC')->addHour();

    return app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($listing, $startsAt): MktLiveSession {
        $sessionId = app(ScheduleLiveSession::class)->handle(
            listingId: $listing->id,
            authorProfileId: $listing->author_profile_id,
            startsAt: $startsAt,
            timezone: 'Europe/Moscow',
        );

        return MktLiveSession::query()->findOrFail($sessionId);
    });
}
