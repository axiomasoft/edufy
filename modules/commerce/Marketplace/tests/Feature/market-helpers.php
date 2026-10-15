<?php

declare(strict_types=1);

use Billing\Application\Webhooks\ProcessWebhookEvent;
use Billing\Application\Webhooks\ReceiveProviderWebhook;
use Billing\Tests\Support\BillingPolicy;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Marketplace\Application\Ports\Identity\PlatformModerationReader;
use Marketplace\Application\Ports\Learning\CourseReader;
use Marketplace\Application\Ports\Platform\SettingsPort;
use Marketplace\Application\Ports\School\PrescreenPort;
use Marketplace\Domain\Market\Actions\AnnounceCommissionChange;
use Marketplace\Domain\Market\Actions\ApproveSubmission;
use Marketplace\Domain\Market\Actions\PurchaseListing;
use Marketplace\Domain\Market\Actions\SendListingToModeration;
use Marketplace\Domain\Market\Actions\SubmitAuthorForVerification;
use Marketplace\Domain\Market\Actions\VerifyAuthor;
use Marketplace\Domain\Market\Enums\MktAuthorStatus;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktCommissionScheduleEntry;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Services\MarketPrescreenRunner;
use Marketplace\Tests\Support\IdentityWorld;

/**
 * @return array{0: object{id: string}, 1: object{id: string}, 2: MktAuthorProfile, 3: MktListing}
 */
function marketActors(): array
{
    bindMarketCourse(true);
    $author = marketUser();
    $moderator = marketUser();
    $profile = MktAuthorProfile::factory()->create([
        'user_id' => $author->id,
        'status' => MktAuthorStatus::Draft->value,
        'display_name' => 'Автор',
        'subjects' => ['math'],
        'verification' => ['document' => 'passport'],
    ]);
    $listing = MktListing::factory()->create([
        'author_profile_id' => $profile->id,
        'price' => '1500.00',
        'kind' => 'recorded',
        'age_from' => 10,
        'age_to' => 15,
        'status' => MktListingStatus::Draft->value,
    ]);

    return [$author, $moderator, $profile, $listing];
}

/**
 * C4.1: identity is another service; Marketplace only keeps user ids (no FK, no Identity model). A test actor is an id.
 *
 * @return object{id: string}
 */
function marketUser(array $attributes = []): object
{
    marketCanonicalReferenceDouble();
    $id = (string) Str::uuid7();
    IdentityWorld::bind()->users[$id] = $attributes['birth_date'] ?? null;

    return (object) ['id' => $id, 'birth_date' => $attributes['birth_date'] ?? null];
}

/** identity.assert_canonical_reference_v1 is identity-owned (tools/bin/db); module tests install an accept-all double. */
function marketCanonicalReferenceDouble(): void
{
    DB::unprepared('CREATE SCHEMA IF NOT EXISTS identity');
    DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid) RETURNS void
LANGUAGE plpgsql AS $$ BEGIN RETURN; END $$;
SQL);
}

function bindMarketModerator(string $moderatorId): void
{
    app()->instance(PlatformModerationReader::class, new class($moderatorId) implements PlatformModerationReader
    {
        public function __construct(private string $moderatorId) {}

        public function canReviewClubVetting(string $userId): bool
        {
            return $userId === $this->moderatorId;
        }

        public function actorIdsForClubVetting(): array
        {
            return [$this->moderatorId];
        }
    });
}

/**
 * @return array{0: object{id: string}, 1: object{id: string}, 2: MktAuthorProfile, 3: MktListing}
 */
function publishedMarketListing(): array
{
    [$author, $moderator, $profile, $listing] = marketActors();
    bindMarketModerator($moderator->id);
    app()->instance(PrescreenPort::class, new class implements PrescreenPort
    {
        public function start(array $verification): array
        {
            return ['verdict' => 'allow', 'request_id' => (string) Str::uuid7()];
        }
    });

    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($author, $moderator, $profile, $listing): void {
        app(SubmitAuthorForVerification::class)->handle(profileId: $profile->id, actorId: $author->id);
        app(VerifyAuthor::class)->handle(profileId: $profile->id, actorId: $moderator->id);
        app(SendListingToModeration::class)->handle(listingId: $listing->id, actorId: $author->id);
        $submissionId = (string) $listing->submissions()->value('id');
        app(MarketPrescreenRunner::class)->run(submissionId: $submissionId);
        app(ApproveSubmission::class)->handle(submissionId: $submissionId, actorId: $moderator->id);
    });

    $listing->update(['commission_rate' => '0.1500', 'age_to' => 99]);

    return [$author, $moderator, $profile->refresh(), $listing->refresh()];
}

function marketAdultBirthDate(): string
{
    return CarbonImmutable::now('UTC')->subYears(25)->format('Y-m-d');
}

function marketMinorBirthDate(): string
{
    return CarbonImmutable::now('UTC')->subYears(14)->format('Y-m-d');
}

function marketEnsureAdultThreshold(): void
{
    BillingPolicy::forPlatform();
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        app(SettingsPort::class)->put(
            key: 'marketplace.adult_age_years',
            level: 'platform',
            scopeId: null,
            value: 18,
        );
    });
}

function marketClearAdultThreshold(): void
{
    BillingPolicy::forPlatform(without: ['marketplace.adult_age_years']);
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        app(SettingsPort::class)->forget(
            key: 'marketplace.adult_age_years',
            level: 'platform',
            scopeId: null,
        );
    });
}

/**
 * @return array{0: object{id: string}, 1: object{id: string}, 2: MktAuthorProfile, 3: MktListing}
 */
function marketPurchaseFixture(): array
{
    marketEnsureAdultThreshold();
    [$author, $moderator, $profile, $listing] = publishedMarketListing();

    return [$author, $moderator, $profile, $listing];
}

function marketStartPurchase(string $listingId, string $buyerId, string $studentId, ?string $externalId = null): string
{
    return app(PurchaseListing::class)->execute(
        listingId: $listingId,
        buyerId: $buyerId,
        studentId: $studentId,
        externalPaymentId: $externalId,
    );
}

function marketConfirmPurchaseWebhook(string $externalPaymentId, string $eventId = 'evt_market_paid'): void
{
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($externalPaymentId, $eventId): void {
        $received = app(ReceiveProviderWebhook::class)->execute(
            provider: 'yookassa',
            headers: [],
            payload: [
                'external_event_id' => $eventId,
                'event_type' => 'payment.succeeded',
                'external_payment_id' => $externalPaymentId,
            ],
        );

        $webhookId = $received['webhook_id'];
        if (! is_string($webhookId) || $webhookId === '') {
            throw new LogicException('Webhook receive must return an id.');
        }

        app(ProcessWebhookEvent::class)->execute(webhookId: $webhookId);
    });
}

function marketLinkParentToStudent(string $parentId, string $studentId): void
{
    IdentityWorld::bind()->links[] = [$parentId, $studentId];
}

function marketSeedCommissionSchedule(string $rate = '0.1500'): void
{
    if (MktCommissionScheduleEntry::query()->where('commission_rate', $rate)->exists()) {
        return;
    }

    app(AnnounceCommissionChange::class)->execute(
        commissionRate: $rate,
        announcedAt: CarbonImmutable::now('UTC')->subDays(50),
        effectiveAt: CarbonImmutable::now('UTC')->subDays(5),
    );
}

function marketPaidPurchase(string $listingId, string $buyerId, string $studentId): MktPurchase
{
    marketSeedCommissionSchedule();
    $externalId = (string) Str::uuid7();
    $purchaseId = marketStartPurchase(
        listingId: $listingId,
        buyerId: $buyerId,
        studentId: $studentId,
        externalId: $externalId,
    );

    config(['billing.payment.driver' => 'fake']);
    marketConfirmPurchaseWebhook(externalPaymentId: $externalId, eventId: 'evt_'.$externalId);

    return MktPurchase::query()->findOrFail($purchaseId);
}

/** C3.2: learning owner double for the course facts of a listing (learning itself is skeleton_not_implemented). */
function bindMarketCourse(bool $publishable): void
{
    app()->instance(CourseReader::class, new class($publishable) implements CourseReader
    {
        public function __construct(private readonly bool $publishable) {}

        public function hasPublishableCourse(string $courseId): bool
        {
            return $this->publishable;
        }
    });
}
