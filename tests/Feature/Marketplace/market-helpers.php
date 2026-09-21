<?php

declare(strict_types=1);

use Contingent\Contracts\PrescreenPort;
use Identity\Contracts\PlatformModerationReader;
use Identity\Domain\Models\User;
use Illuminate\Support\Str;
use Marketplace\Domain\Market\Actions\ApproveSubmission;
use Marketplace\Domain\Market\Actions\SendListingToModeration;
use Marketplace\Domain\Market\Actions\SubmitAuthorForVerification;
use Marketplace\Domain\Market\Actions\VerifyAuthor;
use Marketplace\Domain\Market\Enums\MktAuthorStatus;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Services\MarketPrescreenRunner;
use Platform\Contracts\TenantContext;

/**
 * @return array{0: User, 1: User, 2: MktAuthorProfile, 3: MktListing}
 */
function marketActors(): array
{
    $author = User::factory()->create();
    $moderator = User::factory()->create();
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
 * @return array{0: User, 1: User, 2: MktAuthorProfile, 3: MktListing}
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

    app(TenantContext::class)->runPlatform(function () use ($author, $moderator, $profile, $listing): void {
        app(SubmitAuthorForVerification::class)->handle(profileId: $profile->id, actorId: $author->id);
        app(VerifyAuthor::class)->handle(profileId: $profile->id, actorId: $moderator->id);
        app(SendListingToModeration::class)->handle(listingId: $listing->id, actorId: $author->id);
        $submissionId = (string) $listing->submissions()->value('id');
        app(MarketPrescreenRunner::class)->run(submissionId: $submissionId);
        app(ApproveSubmission::class)->handle(submissionId: $submissionId, actorId: $moderator->id);
    });

    return [$author, $moderator, $profile->refresh(), $listing->refresh()];
}
