<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Marketplace\Application\Ports\Moderation\ListingReportStatus;
use Marketplace\Domain\Market\Enums\MktAuthorStatus;
use Marketplace\Domain\Market\Enums\MktSubmissionStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktSubmission;

/** Инв. 100: публикация только из approved-заявки, созданной последней подачей на модерацию. */
final readonly class ListingPublicationGuard
{
    /** @var list<string> */
    private const OPEN = [
        MktSubmissionStatus::Submitted->value,
        MktSubmissionStatus::Prescreen->value,
        MktSubmissionStatus::InReview->value,
        MktSubmissionStatus::ChangesRequested->value,
    ];

    /**
     * @param  array<string, mixed>  $listing
     */
    public function readyForModeration(array $listing): bool
    {
        $listingId = $listing['id'] ?? null;
        if (! is_string($listingId) || ! $this->listingIsComplete($listing) || ! $this->authorVerified($listing)) {
            return false;
        }

        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.listingpublicationguard.readyForModeration', 'commerce');

        return ! MktSubmission::query()->where('listing_id', $listingId)->whereIn('status', self::OPEN)->exists();
    }

    public function publicationAuthorized(string $listingId, ?string $approvingSubmissionId): bool
    {
        $latest = $this->latest($listingId);
        if ($latest === null) {
            return false;
        }
        if ($approvingSubmissionId !== null && $latest->id === $approvingSubmissionId) {
            return in_array($latest->status, [MktSubmissionStatus::InReview, MktSubmissionStatus::Approved], true);
        }

        return $latest->status === MktSubmissionStatus::Approved;
    }

    public function canReturnToDraft(string $listingId, ?string $closingSubmissionId): bool
    {
        $latest = $this->latest($listingId);
        if ($latest === null) {
            return false;
        }
        if ($closingSubmissionId !== null && $latest->id === $closingSubmissionId) {
            return true;
        }

        return in_array($latest->status, [MktSubmissionStatus::Rejected, MktSubmissionStatus::Withdrawn], true);
    }

    public function hasOpenReport(string $listingId): bool
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.listingpublicationguard.hasOpenReport', 'commerce');

        return app(ListingReportStatus::class)->hasOpenReport(listingId: $listingId);
    }

    public function hasConfirmedViolation(string $listingId): bool
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.listingpublicationguard.hasConfirmedViolation', 'commerce');

        return app(ListingReportStatus::class)->hasConfirmedViolation(listingId: $listingId);
    }

    /**
     * @param  array<string, mixed>  $listing
     */
    private function listingIsComplete(array $listing): bool
    {
        if (! is_string($listing['kind'] ?? null) || $listing['kind'] === '' || $listing['price'] === null) {
            return false;
        }
        if (! isset($listing['age_from'], $listing['age_to'])) {
            return false;
        }
        $courseId = $listing['course_id'] ?? null;
        if (! is_string($courseId)) {
            return true;
        }
        try {
            RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.listingpublicationguard.listingIsComplete', 'commerce');

            return app(CourseCompleteness::class)->hasPublishableCourse($courseId);
        } catch (CapabilityUnavailable) {
            // no learning course capability -> the course listing is blocked, never complete.
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $listing
     */
    private function authorVerified(array $listing): bool
    {
        $profileId = $listing['author_profile_id'] ?? null;
        if (! is_string($profileId)) {
            return false;
        }

        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.listingpublicationguard.authorVerified', 'commerce');
        $status = MktAuthorProfile::query()->whereKey($profileId)->value('status');
        $raw = $status instanceof MktAuthorStatus ? $status->value : $status;

        return $raw === MktAuthorStatus::Verified->value;
    }

    private function latest(string $listingId): ?MktSubmission
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.listingpublicationguard.latest', 'commerce');

        return MktSubmission::query()
            ->where('listing_id', $listingId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }
}
